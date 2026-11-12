<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\Block;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\ArrayElement_;
use Compile\Mir\Spread_;
use Compile\Mir\BoolConst;
use Compile\Mir\MethodCall_;
use Compile\Mir\NewObj;
use Compile\Mir\Clone_;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\StaticCall_;
use Compile\Mir\Break_;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Continue_;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
use Compile\Mir\FloatConst;
use Compile\Mir\FunctionDef;
use Compile\Mir\IncDec;
use Compile\Mir\StaticProp_;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\Isset_;
use Compile\Mir\Unset_;
use Compile\Mir\ClassName_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RuntimeFeatures;
use Compile\Mir\StringPool;
use Compile\Mir\SsaBuilder;
use Compile\Mir\GeneratorContext;
use Compile\Mir\ControlFlow;
use Compile\Mir\FunctionEmitFrame;
use Compile\Mir\FunctionSignatures;
use Compile\Mir\ArenaContext;
use Compile\Mir\LocalSlots;
use Compile\Mir\RuntimeLibrary;
use Compile\Mir\EmitVisitor;
use Compile\Mir\BitOp;
use Compile\Mir\BitNot_;
use Compile\Mir\MemoryOp_;
use Compile\Mir\Yield_;
use Compile\Mir\Goto_;
use Compile\Mir\Label_;
use Compile\Mir\RefBind_;
use Compile\Mir\RefAddr_;
use Compile\Mir\Throw_;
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
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\NullConst;
use Compile\Mir\Pass;
use Compile\Mir\Return_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\Foreach_;
use Compile\Mir\For_;
use Compile\Mir\DoWhile_;
use Compile\Mir\While_;
use Compile\Runtime\BareHost;
use Compile\Runtime\UnifiedArrayRuntime;
use Codegen\Llvm\Module as LlvmModule;

/**
 * Calls: free functions, closures, invokes, FFI wrappers, and preparing the
 * argument list against the callee's signature (by-ref, tagged, default padding).
 *
 * A trait on the one {@see EmitLlvm} host — the split is by concern, so a reader
 * opens the file for the thing they are looking at instead of scrolling one
 * 8k-line class. State stays on the host and its collaborators.
 */
trait EmitLlvmCalls
{
    /**
     * Does this call need a cleanup landing pad — some local Own at it and a
     * callee that may throw ({@see \Compile\Mir\NothrowSummary::callNeedsPad})?
     * Consumed by the zero-cost unwind (Task 9.3); emission does not ask yet.
     */
    private function callNeedsPad(Node $call): bool
    {
        return $this->nothrow !== null && $this->nothrow->callNeedsPad($call);
    }

    /**
     * How an FFI call to C symbol `$c` meets stdout's stdio buffer. 1 = drain it
     * first: the call blocks (sleep, poll, accept, recv, read, waitpid, curl,
     * TLS), spawns or ends a process (fork, exec, popen, _exit, kill), or writes
     * an fd directly (`write`) — bytes left buffered across any of those arrive
     * late or out of order. 2 = a stream write whose LAST argument is the FILE*:
     * stderr drains stdout, stdout marks it dirty. 3 = `puts`, always stdout. 0 = untouched. This is the one
     * funnel every `#[Ffi\Symbol]` binding passes through ({@see emitFfiWrapper}).
     */
    private function ffiOutSyncKind(string $c): int
    {
        if ($c === 'fwrite') { return 2; }
        if ($c === 'puts') { return 3; }
        return \in_array($c, \Compile\Mir\RuntimeLibrary::OUT_SYNC_SYMS, true) ? 1 : 0;
    }

    /**
     * Emit an FFI function as a thin wrapper forwarding to its C symbol.
     * The outer signature is the uniform MIR ABI (i64 params / i64 return);
     * each arg is coerced from its i64 carrier to the extern's C type, the
     * extern is called, and its result coerced back to i64. The extern is
     * declared once (deduped via libcExtra). Call sites are unchanged —
     * they invoke `@manticore_<mangled>` like any other function; one that hands C
     * memory to a `string` parameter invokes the variant `$rawMask` names ({@see ffiCallee}).
     */
    private function emitFfiWrapper(FunctionDef $fn, int $rawMask = 0): string
    {
        $cSym = $fn->ffiSymbol;
        // ICU renames its C API with the major version (`u_strToUpper_78`); the
        // bindings carry the plain name and the host's suffix is appended here.
        if (\Manticore\is_icu_library($fn->ffiLibrary)) { $cSym = $cSym . \Manticore\icu_symbol_suffix(); }
        $ret = $fn->ffiRetCType;
        // `#[Ffi\Library('name')]` → a link requirement. Collected at the
        // WRAPPER, so the set is exactly what this module emitted rather than
        // everything the source happened to declare. 'c' is implicit.
        if ($fn->ffiLibrary !== '' && $fn->ffiLibrary !== 'c') {
            $this->ffiLibs[$fn->ffiLibrary] = true;
        }
        $paramSig = '';
        $first = true;
        foreach ($fn->params as $p) {
            if (!$first) { $paramSig .= ', '; }
            $first = false;
            $paramSig .= 'i64 %arg.' . $p->name;
        }
        // Linkage mirrors emitFunction (EmitLlvmModule): a PRELUDE FFI wrapper
        // (e.g. `__mc_libc_fclose`, declared in prelude/resource.php) is compiled
        // into EVERY module — both a user program's `.o` AND the prebuilt stdlib
        // `.o` — so external linkage duplicate-symbols on GNU ld (Apple ld64
        // coalesces; GNU ld errors "multiple definition"). linkonce_odr merges the
        // identical bodies. A NON-prelude FFI binding (`Runtime\Libc\strcmp`) is
        // defined in ONE module and referenced across the .o boundary; it must stay
        // external, or `--gc-sections` drops the linkonce copy and the reference
        // goes undefined. Bodies are deterministic per C symbol → ODR-safe.
        $ffiLinkage = $fn->isPrelude || $rawMask !== 0 ? 'linkonce_odr ' : '';
        $out = 'define ' . $ffiLinkage . 'i64 @manticore_' . $this->mangle($fn->name) . self::ffiVariantSuffix($rawMask) . '(' . $paramSig . ") {\nentry:\n";
        $cargs = [];
        // C may write into a string it is handed: after the call its header knows nothing about the bytes any more
        $mutated = '';
        $idx = 0;
        foreach ($fn->params as $p) {
            $ct = $fn->ffiParamCTypes[$idx] ?? 'i64';
            $src = '%arg.' . $p->name;
            if ($ct === 'ptr') {
                $r = $this->ssa->allocReg();
                $out .= '  ' . $r . ' = inttoptr i64 ' . $src . " to ptr\n";
                $cargs[] = 'ptr ' . $r;
                if ($p->type->kind === Type::KIND_STRING && (($rawMask >> $idx) & 1) === 0) { $mutated .= '  call void @__mir_str_mutated(ptr ' . $r . ")\n"; }
            } elseif ($ct === 'double') {
                $r = $this->ssa->allocReg();
                $out .= '  ' . $r . ' = bitcast i64 ' . $src . " to double\n";
                $cargs[] = 'double ' . $r;
            } elseif ($ct === 'i1' || $ct === 'i8' || $ct === 'i16' || $ct === 'i32') {
                // Narrow the i64 carrier to the C parameter's real width. The
                // upper bits were never the callee's to read — AAPCS64 and SysV
                // both leave them unspecified for a narrow argument — but a
                // VARIADIC arg is read off the stack at its natural size, so the
                // width has to be right there.
                $r = $this->ssa->allocReg();
                $out .= '  ' . $r . ' = trunc i64 ' . $src . ' to ' . $ct . "\n";
                $cargs[] = $ct . ' ' . $r;
            } elseif ($ct === 'float') {
                // C `float` is 32-bit; the carrier holds a double's bit pattern.
                $rd = $this->ssa->allocReg();
                $r = $this->ssa->allocReg();
                $out .= '  ' . $rd . ' = bitcast i64 ' . $src . " to double\n";
                $out .= '  ' . $r . ' = fptrunc double ' . $rd . " to float\n";
                $cargs[] = 'float ' . $r;
            } else {
                $cargs[] = 'i64 ' . $src;
            }
            $idx = $idx + 1;
        }
        // A VARIADIC C function (`#[Ffi\Variadic($fixed)]`): declare and CALL
        // with an explicit variadic function type — `ret (t0, …, ...)` — so the
        // backend applies the target's variadic ABI. Darwin arm64 passes varargs
        // on the STACK, so a plain fixed-arity call hands the callee register
        // garbage where it does `va_arg`. `$variadicFixed` is the count of NAMED
        // params (those before the `...`), or -1 for an ordinary symbol.
        //
        // The two locals below are the call-type token and the declare's param
        // list. Both branches assign PLAIN STRINGS, never a maybe-null local — a
        // `?string` here once read as garbage under the self-built compiler and
        // the wrapper emitted `call <ptr> @fclose`. Same rule as the carrier
        // field itself; {@see \Compile\Mir\FunctionDef}.
        $variadicFixed = $fn->ffiVariadicFixed;
        $callTypeTok = $ret;
        $declParams = \implode(', ', $fn->ffiParamCTypes);
        if ($variadicFixed >= 0) {
            $named = \array_slice($fn->ffiParamCTypes, 0, $variadicFixed);
            $sig = \implode(', ', $named) . ($named === [] ? '' : ', ') . '...';
            $callTypeTok = $ret . ' (' . $sig . ')';
            $declParams = $sig;
        }
        // cli_argc/argv are DEFINED in the preamble (they read the argc/argv
        // captured by main), so don't also declare them — a declare + define
        // of one symbol is an LLVM redefinition error.
        if ($cSym !== 'manticore_cli_argc' && $cSym !== 'manticore_cli_argv') {
            // `#[Ffi\Weak]`: a symbol that may be absent on this target (e.g.
            // epoll_* on macOS) binds to null via extern_weak; the call is
            // guarded by a runtime OS branch so it never fires where absent.
            $weak = $fn->ffiWeak ? 'extern_weak ' : '';
            if ($fn->ffiWeak) { $this->weakSyms[$cSym] = true; }
            $line = 'declare ' . $weak . $ret . ' @' . $cSym . '(' . $declParams . ')';
            // TWO bindings of one C symbol must agree about its C signature.
            // libcExtra is keyed by symbol, so without this check the second
            // binding's declare is simply dropped and whichever wrapper was
            // emitted first decides what every call site is typed against —
            // silently, and in emission order, which is not a property anyone
            // reasons about. The mismatch is the SSL_read bug's shape: one
            // binding says the callee returns i32, the other reads x0 as i64
            // and gets whatever the upper half happened to hold.
            $prev = $this->libcExtra[$cSym] ?? '';
            if ($prev !== '' && $prev !== $line) {
                throw new \RuntimeException(
                    'conflicting FFI declarations for C symbol "' . $cSym . '": '
                    . $fn->name . ' declares `' . $line . '` but '
                    . ($this->ffiDeclOwner[$cSym] ?? '(a builtin)')
                    . ' already declared `' . $prev
                    . '`. Every binding of one C symbol must agree — annotate the'
                    . ' parameters and return with #[Ffi\\CType] so they do.');
            }
            $this->libcExtra[$cSym] = $line;
            $this->ffiDeclOwner[$cSym] = $fn->name;
        }
        $callArgs = \implode(', ', $cargs);
        $syncKind = $this->ffiOutSyncKind($cSym);
        if ($syncKind === 3) {
            $this->rt->needsOutBuf = true;
            $out .= "  call void @__mir_out_note()\n";
        } elseif ($syncKind === 1) {
            $this->rt->needsOutBuf = true;
            $out .= "  call void @__mir_out_sync()\n";
        } elseif ($syncKind === 2 && $cargs !== []) {
            $this->rt->needsOutBuf = true;
            $out .= '  call void @__mir_out_stream(' . $cargs[\count($cargs) - 1] . ")\n";
        }
        if ($ret === 'void') {
            $out .= '  call ' . $callTypeTok . ' @' . $cSym . '(' . $callArgs . ")\n" . $mutated;
            $out .= "  call void @__mc_exc_poll()\n";
            $out .= "  ret i64 0\n";
        } else {
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call ' . $callTypeTok . ' @' . $cSym . '(' . $callArgs . ")\n" . $mutated;
            $out .= "  call void @__mc_exc_poll()\n";
            if ($ret === 'ptr') {
                $ri = $this->ssa->allocReg();
                $out .= '  ' . $ri . ' = ptrtoint ptr ' . $r . " to i64\n";
                $out .= '  ret i64 ' . $ri . "\n";
            } elseif ($ret === 'double') {
                $ri = $this->ssa->allocReg();
                $out .= '  ' . $ri . ' = bitcast double ' . $r . " to i64\n";
                $out .= '  ret i64 ' . $ri . "\n";
            } elseif ($ret === 'i1') {
                $ri = $this->ssa->allocReg();
                $out .= '  ' . $ri . ' = zext i1 ' . $r . " to i64\n";
                $out .= '  ret i64 ' . $ri . "\n";
            } elseif ($ret === 'float') {
                // C `float` is 32-bit; the PHP carrier is a double bit-cast into
                // i64. Widen first, then reinterpret.
                $rd = $this->ssa->allocReg();
                $ri = $this->ssa->allocReg();
                $out .= '  ' . $rd . ' = fpext float ' . $r . " to double\n";
                $out .= '  ' . $ri . ' = bitcast double ' . $rd . " to i64\n";
                $out .= '  ret i64 ' . $ri . "\n";
            } elseif ($ret === 'i32' || $ret === 'i16' || $ret === 'i8') {
                // A NARROW C integer return must be extended into the i64
                // carrier, and the direction is the C type's signedness: the
                // callee wrote only the low half, so a signed -1 read as i64
                // would answer 4294967295. That is exactly how SSL_read's
                // WANT_READ became a 4 GB memmove length.
                // {@see LowerFromAst::ffiCTypeToken}
                $ext = $fn->ffiRetUnsigned ? 'zext' : 'sext';
                $ri = $this->ssa->allocReg();
                $out .= '  ' . $ri . ' = ' . $ext . ' ' . $ret . ' ' . $r . " to i64\n";
                $out .= '  ret i64 ' . $ri . "\n";
            } else {
                $out .= '  ret i64 ' . $r . "\n";
            }
        }
        $out .= "}\n\n";
        return $out;
    }

    /**
     * `$x instanceof T` → 1/0. The set of matching class_ids is fixed
     * at compile time (T + descendants, or classes implementing the
     * interface T, or — for `Stringable` — classes with `__toString`);
     * emit `load class_id` then an OR-chain of `icmp eq`.
     */
    /**
     * `$a ?? $b`. Null-ness is compile-time: a null-typed left yields
     * the fallback; a non-null scalar yields the left; a ptr-flavored
     * (string/obj/unknown) left gets a runtime `!= null` check.
     */
    /**
     * Closure literal → a heap struct of captured values (i64 each).
     * The closure value is the struct ptr; the fn itself is the
     * top-level `__closure_N` synthesised at lowering.
     */
    /**
     * The wrapper a call of `$fname` with `$args` invokes. C may write into a PHP string it is handed, so the wrapper
     * forgets what the string's header caches; an argument that is an address of C memory (`\Ffi\Ptr`, an int) has no
     * header, and what lies in front of it is not ours to read or write. Only the call site knows which it is: it names
     * the variant that leaves those parameters alone. An erased word is taken for a string.
     * @param Node[] $args
     */
    private function ffiCallee(string $fname, array $args): string
    {
        $sym = $this->mangle($fname);
        $fn = $this->ffiFns[$fname] ?? null;
        if ($fn === null) { return $sym; }
        $mask = 0;
        foreach ($fn->params as $i => $p) {
            if ($p->type->kind !== Type::KIND_STRING || $args === []) { continue; }
            $a = $args[$i] ?? $args[\count($args) - 1];
            $t = $a->type;
            if ($a->kind === Node::KIND_SPREAD) { $t = $a->operand->type->element ?? Type::unknown(); }
            elseif (!isset($args[$i])) { continue; }
            if ($t->kind !== Type::KIND_STRING && $t->kind !== Type::KIND_CELL && $t->kind !== Type::KIND_UNKNOWN) { $mask |= 1 << $i; }
        }
        if ($mask === 0) { return $sym; }
        $sym .= self::ffiVariantSuffix($mask);
        if (!isset($this->ffiVariants[$sym])) {
            $this->ffiVariants[$sym] = true;
            $ssa = $this->ssa;
            $this->ssa = new SsaBuilder();
            $this->ssa->reset();
            $this->dynfExtraBodies .= $this->emitFfiWrapper($fn, $mask) . "\n";
            $this->ssa = $ssa;
        }
        return $sym;
    }

    private static function ffiVariantSuffix(int $rawMask): string
    {
        return $rawMask === 0 ? '' : '__raw' . (string)$rawMask;
    }

    /** How a closure env word of static type `$t` is read back into a cell ({@see biMcReflCloCap}). */
    private function capKindOf(Type $t): int
    {
        $k = $t->kind;
        if ($k === Type::KIND_INT) { return \Compile\MemoryAbi::RMETA_CAP_INT; }
        if ($k === Type::KIND_FLOAT) { return \Compile\MemoryAbi::RMETA_CAP_FLOAT; }
        if ($k === Type::KIND_BOOL) { return \Compile\MemoryAbi::RMETA_CAP_BOOL; }
        if ($k === Type::KIND_STRING) { return \Compile\MemoryAbi::RMETA_CAP_STRING; }
        if ($k === Type::KIND_ARRAY) { return \Compile\MemoryAbi::RMETA_CAP_ARRAY; }
        if ($k === Type::KIND_CLOSURE || ($k === Type::KIND_OBJ && !$this->isEnumType($t))) { return \Compile\MemoryAbi::RMETA_CAP_OBJECT; }
        if ($k === Type::KIND_CELL) { return \Compile\MemoryAbi::RMETA_CAP_CELL; }
        return \Compile\MemoryAbi::RMETA_CAP_UNSUPPORTED;
    }

    private function emitClosure(Closure_ $n): string
    {
        $cl = $n;
        $cnt = \count($cl->captures);
        // Layout: [fn_ptr, cap0, cap1, ...]. The fn ptr at slot 0 lets a
        // closure invoked through a `Closure`-typed value (returned /
        // passed) dispatch indirectly; captures follow at slot 1+.
        //
        // The env carries a LIFETIME HEADER at negative offsets — the string
        // header's shape, exactly as a Generator frame does, so no capture
        // offset moves and a misrouted generic release still frees the right
        // base: `[MAGIC@-32, retain@-24, drop@-16, rc@-8]`. Without it neither
        // the env nor the +1 this function takes on every captured
        // string/array/object was EVER freed — 16 B per closure plus the whole
        // captured value, at every evaluation of the literal (measured: 80 B an
        // iteration for a captured string, 112 for an array).
        $fnName = '__closure_' . (string)$cl->id;
        $shape = ((1 + $cnt) << 1) | (($this->closureHasThis[$fnName] ?? false) ? 1 : 0);
        $hdr = \Compile\MemoryAbi::STRING_HEADER_SIZE;
        // two words past the captures: the object handle, then the var_dump view string (or 0)
        $sz = $hdr + 8 * (3 + $cnt);
        $base = $this->ssa->allocReg();
        $out = '  ' . $base . ' = call ptr @__mir_alloc(i64 ' . (string)$sz . ")\n";
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = getelementptr inbounds i8, ptr ' . $base
              . ', i64 ' . (string)$hdr . "\n";
        $this->rt->needsClosureRc = true;
        $flavors = $this->closureCaptureFlavors($cl);
        $refcap = false;
        foreach ($flavors as $fl) {
            if (self::closureRefcapKind($fl) !== 0) { $refcap = true; }
        }
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::STRING_HASH_OFFSET,
            (string)(\Compile\MemoryAbi::CLOSURE_TAG_MAGIC | ($shape << \Compile\MemoryAbi::CLOSURE_SHAPE_SHIFT)
                | ($refcap ? \Compile\MemoryAbi::CLOSURE_REFCAP_BIT : 0)));
        // The per-closure retain/drop pair; both null when the closure owns
        // nothing through its env, which keeps release a plain free.
        $dropV = '0';
        $retV = '0';
        if ($this->closureOwnsCaptures($flavors)) {
            $this->closureDrops[$fnName] = $flavors;
            $dropReg = $this->ssa->allocReg();
            $out .= '  ' . $dropReg . ' = ptrtoint ptr @manticore_'
                  . $this->mangle($fnName . '__mc_drop') . " to i64\n";
            $dropV = $dropReg;
            $retReg = $this->ssa->allocReg();
            $out .= '  ' . $retReg . ' = ptrtoint ptr @manticore_'
                  . $this->mangle($fnName . '__mc_retain') . " to i64\n";
            $retV = $retReg;
        }
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::CLOSURE_RETAIN_OFFSET, $retV);
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::CLOSURE_DROP_OFFSET, $dropV);
        $out .= $this->closureHdrStore($buf, \Compile\MemoryAbi::STRING_RC_OFFSET, '1');
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = ptrtoint ptr @manticore_' . $this->mangle($fnName) . " to i64\n";
        $out .= '  store i64 ' . $fp . ', ptr ' . $buf . "\n";
        $i = 0;
        foreach ($cl->captures as $c) {
            if (($cl->captureByRef[$i] ?? false) && $c->kind === Node::KIND_LOAD_LOCAL) {
                // `use (&$x)`: pack the ADDRESS of $x's slot so the closure
                // body (a byRef param → refLocal) reads/writes the original.
                // Already-ref enclosing locals hold the address; plain locals
                // take the slot address. No rc retain on a raw address.
                $name = $c->name;
                $capV = $this->ssa->allocReg();
                if (isset($this->locals->globalBacked[$name])) {
                    // `global $x` / a superglobal-shared name has no frame slot: its
                    // storage is the module cell, whose address is the reference.
                    $out .= '  ' . $capV . ' = ptrtoint ptr ' . $this->locals->globalBacked[$name] . " to i64\n";
                } elseif (isset($this->locals->refLocals[$name])) {
                    $out .= '  ' . $capV . ' = load i64, ptr ' . $this->locals->slots[$name] . "\n";
                } else {
                    $out .= '  ' . $capV . ' = ptrtoint ptr ' . $this->locals->slots[$name] . " to i64\n";
                }
                // The env is one more holder of the box (a no-op on an address
                // that is not one); its `__mc_drop` gives the count back.
                $cbp = $this->ssa->allocReg();
                $out .= '  ' . $cbp . ' = inttoptr i64 ' . $capV . " to ptr\n";
                $out .= '  call void @__mir_ref_retain(ptr ' . $cbp . ")\n";
            } else {
                $out .= $this->emitNode($c);
                $out .= $this->coerceToI64();
                $capV = $this->lastValue;
                // The closure co-owns a reference to each captured rc value. A
                // CELL/UNKNOWN capture — a resource/object read off a `mixed` or
                // bare array, or a `T|false` return — needs a TAG-checked retain:
                // rcRetainByType only handles concrete obj/array/string and would
                // no-op it, leaving the closure a dangling pointer once the
                // enclosing scope frees the value (use-after-free — surfaced by a
                // fiber that captures a socket and runs after the accept loop
                // reassigned the variable).
                $ck = $c->type->kind;
                if ($ck === Type::KIND_CELL || $ck === Type::KIND_UNKNOWN) {
                    $this->rt->needsRc = true;
                    $this->rt->needsStrRc = true;
                    $out .= '  call void @__mir_cell_retain(i64 ' . $capV . ")\n";
                    // …and the other half: cell_retain answers on the cell tag
                    // and does NOTHING for an untagged word, so a container on
                    // an erased slot — a bare `array` hint lowers to unknown —
                    // was captured without being co-owned. An argument with no
                    // other owner (an array LITERAL passed straight into the
                    // call) was then freed at the caller's scope exit and the
                    // closure read freed memory. The two are disjoint.
                    $out .= $this->rawContainerRetainIr($capV);
                } else {
                    $out .= $this->rcRetainByType($c, $capV, null, 1);
                }
            }
            $gep = $this->ssa->allocReg();
            $out .= '  ' . $gep . ' = getelementptr inbounds i64, ptr ' . $buf . ', i64 ' . (string)($i + 1) . "\n";
            $out .= '  store i64 ' . $capV . ', ptr ' . $gep . "\n";
            $this->closureCapKinds[$fnName][$i] = ($cl->captureByRef[$i] ?? false) ? \Compile\MemoryAbi::RMETA_CAP_UNSUPPORTED : $this->capKindOf($c->type);
            $i = $i + 1;
        }
        $out .= $this->closureTailIr($buf, (string)(1 + $cnt), $this->closureViewWord($n));
        // Every capture is in place: the collector may walk the env from here.
        if ($refcap) { $out .= '  call void @__mir_closure_birth(ptr ' . $buf . ")\n"; }
        $this->lastValue = $buf;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** The env's tail: a fresh object handle at slot `$slots`, the view word at `$slots + 1`. */
    private function closureTailIr(string $buf, string $slots, string $view): string
    {
        $hp = $this->ssa->allocReg();
        $out = '  ' . $hp . ' = getelementptr inbounds i64, ptr ' . $buf . ', i64 ' . $slots . "\n";
        $op = $this->ssa->allocReg();
        $out .= '  ' . $op . ' = getelementptr i8, ptr ' . $hp . ', i64 -' . (string)\Compile\MemoryAbi::OBJECT_HANDLE_OFFSET . "\n";
        $out .= '  call void @__mir_obj_handle_alloc(ptr ' . $op . ")\n";
        $vp = $this->ssa->allocReg();
        $out .= '  ' . $vp . ' = getelementptr inbounds i64, ptr ' . $hp . ", i64 1\n";
        return $out . '  store i64 ' . $view . ', ptr ' . $vp . "\n";
    }

    /** What {@see closureViewWord} reads; empty when the program dumps no closure. */
    private function collectClosureViews(\Compile\Mir\Module $module): void
    {
        $this->closureDefs = [];
        $this->closureSites = [];
        $this->closureLines = [];
        $dumps = false;
        foreach ($module->functions as $f) {
            if ($f->name === '__mir_dump_closure') { $dumps = true; }
        }
        if (!$dumps) { return; }
        foreach ($module->functions as $f) {
            if (!$f->isPrelude && \str_starts_with($f->name, '__closure_')) { $this->closureDefs[$f->name] = $f; }
            $this->collectClosureSites($f->body, $f->name);
        }
    }

    /** @var array<string, \Compile\Mir\FunctionDef> */
    private array $closureDefs = [];
    /** @var array<string, string> closure fn name → the fn that holds its literal */
    private array $closureSites = [];
    /** @var array<string, int> closure fn name → the literal's line */
    private array $closureLines = [];

    /**
     * What var_dump shows of a closure, as one literal `name \1 file \1 line \1 params \1 captures \1 kinds`
     * (kinds: `0` + RMETA capture code, +8 for by-ref). `0` when the program dumps none.
     */
    private function closureViewWord(Closure_ $n): string
    {
        $fnName = '__closure_' . (string)$n->id;
        $fd = $this->closureDefs[$fnName] ?? null;
        if ($fd === null) { return '0'; }
        /** @var string[] $names */
        $names = [];
        $kinds = '';
        foreach ($n->captures as $i => $c) {
            $names[] = $c instanceof \Compile\Mir\LoadLocal ? $c->name : 'this';
            $k = $this->capKindOf($c->type);
            $kinds .= \chr(48 + (($n->captureByRef[$i] ?? false) && $k !== \Compile\MemoryAbi::RMETA_CAP_UNSUPPORTED ? $k + 8 : $k));
        }
        /** @var string[] $params */
        $params = [];
        foreach (\array_slice($fd->params, \count($n->captures)) as $p) {
            $params[] = ($p->default !== null || $p->variadic ? '?' : '') . ($p->byRef ? '&' : '') . '$' . $p->name;
        }
        $view = \implode("\x01", [$this->closureViewName($fnName, $fd->file), $fd->file, (string)$n->line,
            \implode(',', $params), \implode(',', $names), $kinds]);
        return 'ptrtoint (ptr ' . $this->strLitId($this->pool->intern($view)) . ' to i64)';
    }

    private function collectClosureSites(Node $n, string $in): void
    {
        if ($n instanceof Closure_) {
            $this->closureSites['__closure_' . (string)$n->id] = $in;
            $this->closureLines['__closure_' . (string)$n->id] = $n->line;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) { $this->collectClosureSites($c, $in); }
    }

    /** php 8.4's `{closure:<where>:<line>}`, where = the file, the enclosing `f()` / `C::m()` / closure. */
    private function closureViewName(string $fnName, string $file): string
    {
        $from = $this->closureSites[$fnName] ?? '';
        $where = $file;
        if (\str_starts_with($from, '__closure_')) {
            $where = $this->closureViewName($from, $file);
        } elseif ($from !== '' && $from !== '__main') {
            $where = $from . '()';
            for ($i = \strlen($from) - 3; $i > 0; $i--) {
                $cls = \substr($from, 0, $i);
                if ($from[$i] === '_' && $from[$i + 1] === '_' && isset($this->classes[$cls])) {
                    $where = \ltrim($this->classes[$cls]->display(), '\\') . '::' . \substr($from, $i + 2) . '()';
                    break;
                }
            }
        }
        return '{closure:' . $where . ':' . (string)($this->closureLines[$fnName] ?? 0) . '}';
    }

    /** Register set by {@see closureHdrLoad} alongside its returned value. */
    private string $closureHdrLoadOut = '';

    /** One header word of a closure env, read through its VALUE pointer; the
     *  IR lands in {@see $closureHdrLoadOut}. */
    private function closureHdrLoad(string $env, int $offset): string
    {
        $p = $this->ssa->allocReg();
        $out  = '  ' . $p . ' = getelementptr inbounds i8, ptr ' . $env
              . ', i64 ' . (string)$offset . "\n";
        $v = $this->ssa->allocReg();
        $out .= '  ' . $v . ' = load i64, ptr ' . $p . "\n";
        $this->closureHdrLoadOut = $out;
        return $v;
    }

    /** One header word of a closure env, written through its VALUE pointer. */
    private function closureHdrStore(string $env, int $offset, string $value): string
    {
        $p = $this->ssa->allocReg();
        $out  = '  ' . $p . ' = getelementptr inbounds i8, ptr ' . $env
              . ', i64 ' . (string)$offset . "\n";
        $out .= '  store i64 ' . $value . ', ptr ' . $p . "\n";
        return $out;
    }

    /**
     * The rc flavor of each capture, in slot order, read from the LITERAL's
     * capture expressions — the only faithful description of what the env
     * holds. ⚠ NOT the closure body's capture params: the uniform closure ABI
     * types a scalar param as a CELL and the body unboxes it, so reading the
     * flavors there had the drop call `__mir_cell_drop` on a raw string pointer
     * — a silent no-op, and the captured value went on leaking while the env
     * itself was correctly freed.
     *
     * It is the exact mirror of the retain {@see emitClosure} emits, which is
     * what makes the generated pair balanced by construction:
     *   - a BY-REF capture packs the ADDRESS of the enclosing slot, never a
     *     value ⇒ skipped;
     *   - CELL / UNKNOWN was co-owned by `__mir_cell_retain` ⇒ `__mir_cell_drop`
     *     (the `rawContainerRetainIr` half has no mirror — that stays a leak,
     *     never an over-release);
     *   - everything else goes through `rcRetainByType`, which co-owns exactly
     *     string / array / obj / closure, so those and only those are dropped.
     * An owned producer transfers its +1 instead of being retained; either way
     * the env holds exactly ONE reference, so one drop is right.
     *
     * @return string[] per-capture flavor, '' = nothing to own
     */
    private function closureCaptureFlavors(Closure_ $cl): array
    {
        $flavors = [];
        $i = 0;
        foreach ($cl->captures as $c) {
            $ref = ($cl->captureByRef[$i] ?? false) && $c->kind === Node::KIND_LOAD_LOCAL;
            $i = $i + 1;
            // A by-ref capture holds a count on the reference box. The value
            // inside is dropped by the flavor its maker knows — only a box this
            // frame made has one here; any other (a by-ref param's, an outer
            // capture's) is freed without it, a leak rather than a misroute.
            if ($ref) {
                $bn = $c->name;
                $flavors[] = 'ref:' . (isset($this->locals->ownedBoxes[$bn]) ? $this->ownedBoxFlavor($bn) : '');
                continue;
            }
            // The late-bound `$this` placeholder of a top-level closure: bind
            // stores the RAW object pointer there, which a cell flavor ignores.
            if ($i === 1 && $c->kind === Node::KIND_NULL_CONST
                && ($this->closureHasThis['__closure_' . (string)$cl->id] ?? false)) {
                $flavors[] = 'obj';
                continue;
            }
            $t = $c->type;
            $k = $t->kind;
            if ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN) { $flavors[] = 'cell'; continue; }
            if ($k === Type::KIND_STRING) { $flavors[] = 'str'; continue; }
            if ($t->isArray()) { $flavors[] = 'arr'; continue; }
            if ($k === Type::KIND_CLOSURE) { $flavors[] = 'closure'; continue; }
            if ($k === Type::KIND_OBJ) {
                $cls = $t->class ?? '';
                if ($cls === 'Ffi\\Ptr' || $cls === 'Generator') { $flavors[] = ''; continue; }
                if ($this->isClosureClass($cls)) { $flavors[] = 'closure'; continue; }
                if ($this->isEnumClass($cls)) { $flavors[] = ''; continue; }
                if ($cls !== '' && isset($this->classes[$cls]) && $this->classes[$cls]->isStruct) {
                    $flavors[] = '';
                    continue;
                }
                $flavors[] = 'obj';
                continue;
            }
            $flavors[] = '';
        }
        return $flavors;
    }

    /**
     * The closure-cycle pass's node kind for a by-ref capture of flavor
     * `$flavor`: a box whose value it can follow — 2 a closure, 3 an array,
     * 4 a cell — or 0 (a box holding nothing that can close a cycle, or one
     * whose value's flavor this frame does not know).
     */
    private static function closureRefcapKind(string $flavor): int
    {
        if ($flavor === 'ref:closure') { return 2; }
        if (\preg_match('/^ref:(arr|vec|assoc)/', $flavor) === 1 && !\str_ends_with($flavor, 'buf')) { return 3; }
        if ($flavor === 'ref:cell') { return 4; }
        return 0;
    }

    /** @param string[] $flavors  Does this env own anything? */
    private function closureOwnsCaptures(array $flavors): bool
    {
        foreach ($flavors as $f) {
            if ($f !== '') { return true; }
        }
        return false;
    }

    /**
     * `@manticore___closure_N__mc_drop` / `__mc_retain` for every capturing
     * closure in this module, emitted after the function bodies. `internal`,
     * like the closure bodies: the name is a per-module counter and the address
     * travels inside the env, never through the linker.
     *
     * The RETAIN twin exists for `Closure::bind`/`bindTo`/`call`, which copy an
     * env slot-for-slot: without it the copy would alias captures it does not
     * own and the original's release would free them underneath it.
     */
    private function emitClosureDropFns(): string
    {
        $out = '';
        if ($this->closureDrops !== []) {
            // The collector's view of a captured object: a heap object that
            // carries the rc tag is a child, anything else is left alone.
            $out .= "define internal void @__mc_cc_obj(i64 %v, i64 %a) {\nentry:\n"
                . "  %lo = icmp ult i64 %v, 65536\n"
                . '  %hi = icmp ugt i64 %v, ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n"
                . "  %bad = or i1 %lo, %hi\n"
                . "  br i1 %bad, label %done, label %chk\n"
                . "chk:\n"
                . "  %op = inttoptr i64 %v to ptr\n"
                . "  %mp = getelementptr inbounds i8, ptr %op, i64 -8\n"
                . "  %m = load i64, ptr %mp\n"
                . '  %ok = icmp eq i64 %m, ' . (string)\Compile\MemoryAbi::RC_TAG_MAGIC . "\n"
                . "  br i1 %ok, label %go, label %done\n"
                . "go:\n"
                . "  call void @__manticore_cc_child_apply(ptr %op, i64 %a)\n"
                . "  br label %done\n"
                . "done:\n  ret void\n}\n";
            if (!$this->rt->needsCc) {
                $this->weakSyms['__manticore_cc_child_apply'] = true;
                $this->weakSyms['__cc_closure_walk'] = true;
                $this->weakSyms['__cc_closure_free'] = true;
                $out .= "declare extern_weak void @__manticore_cc_child_apply(ptr, i64)\n";
                $out .= "declare extern_weak void @__cc_closure_walk(i64, i64)\n";
                $out .= "declare extern_weak void @__cc_closure_free(i64)\n";
                foreach (['__cc_cg_box(i64, i64, i64)', '__cc_cg_ptr(i64, i64)', '__cc_cg_cell(i64, i64)'] as $cg) {
                    $this->weakSyms[\substr($cg, 0, (int)\strpos($cg, '('))] = true;
                    $out .= 'declare extern_weak void @' . $cg . "\n";
                }
            }
        }
        foreach ($this->closureDrops as $fnName => $flavors) {
            $this->ssa->reset();
            $out .= $this->closureRcFn($fnName, $flavors, false);
            $this->ssa->reset();
            $out .= $this->closureRcFn($fnName, $flavors, true);
        }
        return $out;
    }

    /** @param string[] $flavors */
    private function closureRcFn(string $fnName, array $flavors, bool $retain): string
    {
        $suffix = $retain ? '__mc_retain' : '__mc_drop';
        // The DROP twin takes a mode (`$a`): 4 releases every capture; 0..3 are
        // the cycle collector's walk actions over the captured objects (the env
        // is a transparent edge of the object holding its sole reference); -1
        // is the collector freeing that holder, which already reclaimed the
        // captured objects through the walk and so skips them; 5 / 6 are the
        // closure-cycle pass's count / mark walks over boxes, envs and arrays.
        $out = 'define internal void @manticore_' . $this->mangle($fnName . $suffix)
             . ($retain ? "(ptr %env) {\nentry:\n" : "(ptr %env, i64 %a) {\nentry:\n");
        if (!$retain) {
            $out .= "  %ccwalk = icmp ult i64 %a, 4\n";
            $out .= "  br i1 %ccwalk, label %walk, label %cgchk\n";
            // Modes 5 / 6: the closure-cycle pass counting / marking the edges
            // out of this env ({@see EmitLlvmRuntime::ccClosureCycleIr}).
            $out .= "cgchk:\n";
            $out .= "  %cgw = icmp sgt i64 %a, 4\n";
            $out .= "  br i1 %cgw, label %cg, label %rel\n";
            $out .= "cg:\n";
            $j = 0;
            foreach ($flavors as $flavor) {
                $j = $j + 1;
                $bk = self::closureRefcapKind($flavor);
                $cgfn = $bk !== 0 ? '__cc_cg_box' : ($flavor === 'cell' ? '__cc_cg_cell'
                    : ($flavor === 'closure' || $flavor === 'arr' ? '__cc_cg_ptr' : ''));
                if ($cgfn === '') { continue; }
                $wg = $this->ssa->allocReg();
                $out .= '  ' . $wg . ' = getelementptr inbounds i64, ptr %env, i64 ' . (string)$j . "\n";
                $wv = $this->ssa->allocReg();
                $out .= '  ' . $wv . ' = load i64, ptr ' . $wg . "\n";
                $out .= '  call void @' . $cgfn . '(i64 ' . $wv . ($bk !== 0 ? ', i64 ' . (string)$bk : '') . ", i64 %a)\n";
            }
            $out .= "  ret void\n";
            $out .= "walk:\n";
            $j = 0;
            foreach ($flavors as $flavor) {
                $j = $j + 1;
                if ($flavor !== 'obj' && $flavor !== 'closure') { continue; }
                $wg = $this->ssa->allocReg();
                $out .= '  ' . $wg . ' = getelementptr inbounds i64, ptr %env, i64 ' . (string)$j . "\n";
                $wv = $this->ssa->allocReg();
                $out .= '  ' . $wv . ' = load i64, ptr ' . $wg . "\n";
                $out .= '  call void @' . ($flavor === 'obj' ? '__mc_cc_obj' : '__cc_closure_walk')
                      . '(i64 ' . $wv . ", i64 %a)\n";
            }
            $out .= "  ret void\n";
            $out .= "rel:\n";
            $out .= "  %ccfree = icmp slt i64 %a, 0\n";
        }
        $i = 0;
        foreach ($flavors as $flavor) {
            $i = $i + 1;
            if ($flavor === '') { continue; }
            $gep = $this->ssa->allocReg();
            $out .= '  ' . $gep . ' = getelementptr inbounds i64, ptr %env, i64 '
                  . (string)$i . "\n";
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = load i64, ptr ' . $gep . "\n";
            if (\str_starts_with($flavor, 'ref:')) {
                $bp = $this->ssa->allocReg();
                $out .= '  ' . $bp . ' = inttoptr i64 ' . $v . " to ptr\n";
                if ($retain) {
                    $out .= '  call void @__mir_ref_retain(ptr ' . $bp . ")\n";
                    continue;
                }
                $inner = \substr($flavor, 4);
                $last = $this->ssa->allocReg();
                $out .= '  ' . $last . ' = call i1 @__mir_ref_unref(ptr ' . $bp . ")\n";
                $dropL = 'refcap_drop' . (string)$i;
                $doneL = 'refcap_done' . (string)$i;
                $out .= '  br i1 ' . $last . ', label %' . $dropL . ', label %' . $doneL . "\n";
                $out .= $dropL . ":\n";
                if ($inner !== '') {
                    $iv = $this->ssa->allocReg();
                    $out .= '  ' . $iv . ' = load i64, ptr ' . $bp . "\n";
                    $out .= $this->rcReleaseReg($iv, $inner);
                }
                $out .= '  call void @__mir_ref_free(ptr ' . $bp . ")\n";
                $out .= '  br label %' . $doneL . "\n";
                $out .= $doneL . ":\n";
                continue;
            }
            if ($flavor === 'cell') {
                $out .= '  call void @' . ($retain ? '__mir_cell_retain' : '__mir_cell_drop')
                      . '(i64 ' . $v . ")\n";
                continue;
            }
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $v . " to ptr\n";
            if ($flavor === 'str') {
                $fn = $retain ? '__mir_rc_retain_str' : '__mir_rc_release_str';
            } elseif ($flavor === 'arr') {
                $fn = $retain ? '__mir_array_retain' : '__mir_array_release';
            } elseif ($flavor === 'closure') {
                $fn = $retain ? '__mir_closure_retain' : '__mir_closure_release';
            } else {
                $fn = $retain ? '__mir_rc_retain' : '__mir_rc_release';
            }
            if (!$retain && $flavor === 'obj') {
                $out .= '  br i1 %ccfree, label %objskip' . (string)$i . ', label %objrel' . (string)$i . "\n";
                $out .= 'objrel' . (string)$i . ":\n";
                $out .= '  call void @' . $fn . '(ptr ' . $p . ")\n";
                $out .= '  br label %objskip' . (string)$i . "\n";
                $out .= 'objskip' . (string)$i . ":\n";
                continue;
            }
            if (!$retain && $flavor === 'closure') {
                $out .= '  br i1 %ccfree, label %clofree' . (string)$i . ', label %clorel' . (string)$i . "\n";
                $out .= 'clofree' . (string)$i . ":\n";
                $out .= '  call void @__cc_closure_free(i64 ' . $v . ")\n";
                $out .= '  br label %closkip' . (string)$i . "\n";
                $out .= 'clorel' . (string)$i . ":\n";
                $out .= '  call void @' . $fn . '(ptr ' . $p . ")\n";
                $out .= '  br label %closkip' . (string)$i . "\n";
                $out .= 'closkip' . (string)$i . ":\n";
                continue;
            }
            $out .= '  call void @' . $fn . '(ptr ' . $p . ")\n";
        }
        $out .= "  ret void\n}\n";
        return $out;
    }

    /** `$closure(args)` → load captures from the struct, call __closure_N. */
    /**
     * The static methods an erased string-callable invoke can reach, as
     * canonical `Class::method` names (declared case) mapped to true. Built from
     * {@see Module::$callableStaticStrings}: a full `'C::m'` literal names one
     * method; a `'C::'` prefix (the head of `'C::' . $m`) names every static
     * method of C. A name no class declares, an instance method or a method
     * without a body is dropped.
     * @return array<string, bool>
     */
    private function staticStringArms(): array
    {
        if ($this->staticStringArmsDone) { return $this->staticStringArmsMemo; }
        /** @var array<string, string> $byLower */
        $byLower = [];
        foreach ($this->classes as $cn => $_) { $byLower[\strtolower((string)$cn)] = (string)$cn; }
        /** @var array<string, bool> $arms */
        $arms = [];
        foreach ($this->callableStaticStrings as $lit => $_) {
            $lit = (string)$lit;
            $sep = \strpos($lit, '::');
            $cls = $byLower[\strtolower(\ltrim(\substr($lit, 0, $sep), '\\'))] ?? '';
            if ($cls === '') { continue; }
            $want = \substr($lit, $sep + 2);
            for ($c = $cls; $c !== '' && isset($this->classes[$c]); $c = $this->classes[$c]->parent) {
                foreach ($this->classes[$c]->methodNames as $mn => $__) {
                    $mn = (string)$mn;
                    if ($want !== '' && \strcasecmp($mn, $want) !== 0) { continue; }
                    if (isset($arms[$cls . '::' . $mn]) || !$this->methodIsStatic($cls, $mn)
                        || $this->staticMethodHasNoImpl($cls, $mn)) { continue; }
                    $arms[$cls . '::' . $mn] = true;
                }
            }
        }
        $this->staticStringArmsMemo = $arms;
        $this->staticStringArmsDone = true;
        return $arms;
    }

    /** `$f(args)` / call_user_func($f, args) with `$f` a runtime function-name
     *  string. strcmp the name against each arity-compatible FREE user function
     *  and reuse the normal Call path for the match, boxing the result to a
     *  cell; an unmatched name yields null. Method keys (`Class__method`) and
     *  `__main` are excluded (the `__` marker). One arm runs, so re-emitting
     *  args per arm evaluates them once at runtime. */
    private function emitDynFnCall(Invoke_ $iv, string $keyPtr = ''): string
    {
        $this->rt->needsStrcmp = true;
        $this->libcExtra['strcasecmp'] = 'declare i32 @strcasecmp(ptr, ptr)';
        // A caller that already materialized the name (the erased-callee tag
        // dispatch) passes it in — re-emitting the callee there would evaluate
        // it twice and, worse, hand this chain the still-boxed word.
        $out = '';
        $keyP = $keyPtr;
        if ($keyPtr === '') {
            $out = $this->emitNode($iv->callee);
            $out .= $this->coerceToPtr();
            $keyP = $this->lastValue;
            /** @var array<string, string> $owned */
            $owned = [];
            $iv2 = $this->hoistFreshInvokeArgs($iv, $out, $owned);
            if ($iv2 !== $iv) {
                $out .= $this->emitDynFnCall($iv2, $keyP);
                return $out . $this->releaseHoistedArgs($owned);
            }
        }
        $outlined = $this->emitDynCallOutlined($iv, $keyP);
        if ($outlined !== '') {
            return $out . $outlined;
        }
        $argc = \count($iv->args);
        // A `...$arr` spread makes the runtime arg count unknown. HOIST the
        // fixed-prefix arg values and the spread array pointer ONCE, before the
        // candidate loop, so they dominate every sibling hit block — then each
        // candidate's call is built DIRECTLY (see below), never by re-emitting a
        // `Call` per block (that route runs the spread through emitCall/
        // emitBuiltin in each block and a Spread_ the builtins don't handle
        // reads a stale value → an SSA dominance violation). Only a single
        // trailing spread is supported.
        $spreadIdx = -1;
        foreach ($iv->args as $i => $a) {
            if ($a->kind === Node::KIND_SPREAD) {
                if ($spreadIdx !== -1 || $i !== \count($iv->args) - 1) {
                    throw new \RuntimeException('only a single trailing spread into a dynamic function-name callable is supported');
                }
                $spreadIdx = $i;
            }
        }
        $hasSpread = $spreadIdx !== -1;
        $numFixed = $hasSpread ? $spreadIdx : $argc;
        $fixedRegs = [];
        $spreadArr = '';
        if ($hasSpread) {
            for ($fi = 0; $fi < $numFixed; $fi = $fi + 1) {
                $out .= $this->emitNode($iv->args[$fi]);
                $out .= $this->coerceToI64();
                $fixedRegs[] = $this->lastValue;
            }
            $out .= $this->emitSpreadOperand($iv->args[$spreadIdx]->operand);
            $spreadArr = $this->lastValue;
        }
        // Split the candidates BEFORE emitting anything. A candidate can be
        // reached through the TABLE when it takes exactly this site's argument
        // count, has no by-reference parameter (a thunk is handed values; only
        // the arm's re-emitted nodes can bind a caller's slot) and pairs its
        // carriers the way an arm would have to anyway. Everything else keeps
        // its inline arm, and the ARMS COME FIRST: a name matches at most one
        // candidate, so the order is not observable, and it is what keeps the
        // argument expressions evaluated exactly once — a dirty arm that fires
        // evaluates them itself, and the table path below is reached only when
        // none did.
        $dynfSyms = [];
        $packCells = false;
        // The candidate set depends on the argument count alone, so every site of that arity shares it.
        $memoHit = !$hasSpread && isset($this->dynfSymsMemo[$argc]);
        if ($memoHit) {
            $dynfSyms = $this->dynfSymsMemo[$argc];
        } elseif (!$hasSpread) {
            $clean = [];
            foreach ($this->dynfNameableSigs() as $cname => $crt) {
                if (!$this->dynfNameable($cname)) { continue; }
                // Arity by RANGE, not by count: the thunk builds an ordinary call
                // from its loads, so emitCall fills the omitted defaults exactly as
                // it does at a direct site. Requiring the full count left every
                // callee with an optional parameter (trim, json_encode, …) as an
                // inline arm that re-emits the argument nodes — 17k arms on
                // php-cs-fixer, one `new RuntimeException(...)` per arm.
                if (!$this->dynfArityFits($cname, $argc)) { continue; }
                if ($this->anyRefParam($cname)) { continue; }
                // No carrier filter: a cell argument is uniform, so the
                // float-vs-pointer pairing an inline arm cannot even emit is
                // just unboxed by the callee's own parameter coercion.
                $clean[$cname] = $crt;
            }

            if (\count($clean) >= self::DYNF_TABLE_MIN) {
                foreach ($clean as $cname => $crt) {
                    $tsym = $this->dynfThunk($cname, $argc, $crt);
                    if ($tsym !== '') { $dynfSyms[$cname] = $tsym; }
                }
            }
            // A set that shrank below the threshold (a body that would not close)
            // is not worth a table; those candidates go back to being arms.
            if (\count($dynfSyms) < self::DYNF_TABLE_MIN) { $dynfSyms = []; }
        } else {
            // A spread arm builds its call from the HOISTED values already, not
            // from the argument nodes, so it converts to a thunk the same way —
            // only the arity rule differs: the pack supplies whatever the callee
            // wants past the fixed prefix.
            $clean = [];
            foreach ($this->dynfNameableSigs() as $cname => $crt) {
                if (!$this->dynfNameable($cname)) { continue; }
                $cpt = $this->sigs->paramTypes[$cname] ?? [];
                if (\count($cpt) < $numFixed) { continue; }
                if ($this->anyRefParam($cname)) { continue; }
                $clean[$cname] = $crt;
            }
            if (\count($clean) >= self::DYNF_TABLE_MIN) {
                // NARROW FIRST. `->operand` read off a base-`Node` resolves by the
                // wrong offset under the native self-build — that is what SIGSEGVd
                // the t2 build here, and it is the same trap the DynProp_ comment in
                // emitInvoke names. The null element is a real case (a bare `array`
                // pack), so it is tested, not `??`-defaulted.
                $spNode = $this->asSpreadNode($iv->args[$spreadIdx]);
                $spElem = $spNode->operand->type->element;
                $spreadElem = $spElem === null ? Type::unknown() : $spElem;
                // A TYPED pack (int[], string[], P[]) shares the cell thunks — the
                // stdlib's exports, one module set for the rest — instead of a thunk
                // per nameable function for each element type it meets. It goes as
                // it is: the thunk binds it through the callee's spread fill, which
                // decodes each element by the buffer's own hint, so raw words read
                // right and nothing is copied (a copy leaked when the callee threw).
                if ($spreadElem->kind !== Type::KIND_UNKNOWN && $spreadElem->kind !== Type::KIND_CELL) {
                    $spreadElem = Type::cell();
                    $packCells = true;
                }
                foreach ($clean as $cname => $crt) {
                    $tsym = $this->dynfSpreadThunk($cname, $numFixed, $spreadElem, $crt);
                    if ($tsym !== '') { $dynfSyms[$cname] = $tsym; }
                }
            }
            if (\count($dynfSyms) < self::DYNF_TABLE_MIN) { $dynfSyms = []; }
        }
        if (!$memoHit && $dynfSyms !== []) {
            $twElem = null;
            if ($hasSpread) {
                $twSp = $this->asSpreadNode($iv->args[$spreadIdx])->operand->type->element;
                $twElem = $packCells ? Type::cell() : ($twSp === null ? Type::unknown() : $twSp);
            }
            foreach ($this->allTwinTot as $bname => $btot) {
                $bname = (string)$bname;
                // A spread site has no inline twin arms, so the named twins come here too.
                if (isset($this->sigs->returnType[$bname]) || (!$hasSpread && isset($this->builtinTwinTot[$bname]))
                    || isset($this->builtinTwinRef[$bname])) { continue; }
                if (!$hasSpread && ($argc < ($this->builtinTwinReq[$bname] ?? $btot) || $argc > $btot)) { continue; }
                $tsym = $this->dynfTwinThunk($bname, $hasSpread ? $numFixed : $argc, $hasSpread, $twElem);
                if ($tsym !== '') { $dynfSyms[$bname] = $tsym; }
            }
        }
        if (!$hasSpread) { $this->dynfSymsMemo[$argc] = $dynfSyms; }
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $endL = $this->ssa->allocLabel('dynf.end');
        // One cached name resolution per call; every arm then compares ints.
        $keyRaw = $keyP;
        // A leading backslash names the same function (`'\strlen'`).
        $bs0 = $this->ssa->allocReg();
        $out .= '  ' . $bs0 . ' = load i8, ptr ' . $keyP . "\n";
        $isBs0 = $this->ssa->allocReg();
        $out .= '  ' . $isBs0 . ' = icmp eq i8 ' . $bs0 . ", 92\n";
        $tail0 = $this->ssa->allocReg();
        $out .= '  ' . $tail0 . ' = getelementptr i8, ptr ' . $keyP . ", i64 1\n";
        $keyP = $this->ssa->allocReg();
        $out .= '  ' . $keyP . ' = select i1 ' . $isBs0 . ', ptr ' . $tail0 . ', ptr ' . $keyRaw . "\n";
        $idTab = $this->dynfIdTable();
        $idMap = $idTab[2];
        // The row count is READ, not inlined: it is a property of the whole
        // program, and the caller may be a prelude body that every program shares.
        $idCnt = $this->ssa->allocReg();
        $out .= '  ' . $idCnt . ' = load i64, ptr ' . $idTab[0] . ".n\n";
        $out .= $this->dynfCachedRow($keyP, $idTab[0], $idCnt, $rowReg);
        $idp = $this->ssa->allocReg();
        $nameId = $this->ssa->allocReg();
        $hasRow = $this->ssa->allocReg();
        $out .= '  ' . $hasRow . ' = icmp ne ptr ' . $rowReg . ", null\n";
        $rowIdAddr = $this->ssa->allocReg();
        $out .= '  ' . $rowIdAddr . ' = getelementptr i8, ptr ' . $rowReg . ", i64 8\n";
        $rowSafe = $this->ssa->allocReg();
        $out .= '  ' . $rowSafe . ' = select i1 ' . $hasRow . ', ptr ' . $rowIdAddr . ', ptr ' . $this->dynfZeroSym() . "\n";
        $out .= '  ' . $idp . ' = load ptr, ptr ' . $rowSafe . "\n";
        $out .= '  ' . $nameId . ' = ptrtoint ptr ' . $idp . " to i64\n";
        foreach ($this->dynfNameableSigs() as $fname => $rt) {
            if (!$this->dynfNameable($fname)) { continue; }
            if (isset($dynfSyms[$fname])) { continue; }
            $ptypes = $this->sigs->paramTypes[$fname] ?? [];
            $pdefs = $this->sigs->paramDefaults[$fname] ?? [];
            $tot = \count($ptypes);
            $req = 0;
            for ($pi = 0; $pi < $tot; $pi = $pi + 1) {
                if (($pdefs[$pi] ?? null) === null) { $req = $req + 1; }
            }
            // With a spread the runtime argc is unknown; only the fixed prefix
            // gives a static lower bound on the callee arity.
            if ($hasSpread) {
                if ($tot < $numFixed) { continue; }
            } elseif ($argc < $req || ($argc > $tot && !isset($this->userFnNames[$fname]))) {
                continue;
            }
            // Arity alone is not enough to make a candidate emittable. A FLOAT is
            // the one kind whose LLVM carrier is `double` rather than i64/ptr, so
            // pairing a float argument with a pointer parameter (or the reverse)
            // produces IR that does not even verify — `%r = bitcast i64 %x to
            // double` followed by `icmp eq ptr %r, null`. Such a pairing can never
            // be the runtime target anyway (php would TypeError), so drop the arm
            // rather than emit it: `$hf($sock, $timeout)` in __mc_dns_exchange
            // matched `explode(string, string)` on arity and killed the cold seed.
            if (!$hasSpread && !$this->dynArmTypesEmittable($ptypes, $iv->args)) {
                continue;
            }
            $hitL = $this->ssa->allocLabel('dynf.hit');
            $nextL = $this->ssa->allocLabel('dynf.next');
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $nameId . ', ' . (string)$idMap[\strtolower($this->dynfPublicName($fname))] . "\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            if (!$hasSpread && $this->dynByValue && $this->firstRefParamBelow($fname, $argc) >= 0) {
                // An internal function hands its callback values; php warns that a
                // by-reference parameter got one, and a warning here is a throw.
                $out .= $this->emitDynRefByValueError($fname, $this->firstRefParamBelow($fname, $argc));
                $out .= '  br label %' . $endL . "\n";
                $out .= $nextL . ":\n";
                continue;
            }
            if ($hasSpread && $this->anyRefParam($fname)) {
                // This arm's callee takes a parameter by reference, and a spread
                // supplies it from array ELEMENTS — there is no caller variable
                // to bind, so the write would land in a temporary and vanish.
                // Refuse in the arm rather than module-wide: the refusal then
                // costs only the program that actually dispatches here.
                $out .= $this->emitNamedFatal('PHP Fatal error:  cannot pass a spread element by reference to '
                    . $fname . '()');
                $out .= '  br label %' . $endL . "\n";
                $out .= $nextL . ":\n";
                continue;
            }
            if ($hasSpread) {
                // Build the call directly: fixed prefix from the hoisted regs,
                // the rest read from the spread array (element k → param
                // numFixed+k). Matches emitCall's fixed-arity spread contract —
                // the array must supply the callee's remaining params.
                // The element type behind the spread — what each `value_at`
                // hands back, and the only thing that says whether it is already
                // tagged.
                $spreadElem = $iv->args[$spreadIdx]->operand->type->element;
                $argList = '';
                for ($pi = 0; $pi < $tot; $pi = $pi + 1) {
                    if ($pi > 0) { $argList .= ', '; }
                    if ($pi < $numFixed) {
                        $val = $fixedRegs[$pi];
                        $argT = $iv->args[$pi]->type;
                    } else {
                        $ev = $this->ssa->allocReg();
                        $out .= '  ' . $ev . ' = call i64 @__mir_array_value_at(ptr ' . $spreadArr
                              . ', i64 ' . (string)($pi - $numFixed) . ")\n";
                        $val = $ev;
                        $argT = $spreadElem ?? Type::unknown();
                    }
                    // A CELL parameter is NaN-boxed by the CALLER. The non-spread
                    // arm gets this from emitCall; this one builds the call by
                    // hand and used to hand a raw scalar to an untyped (=cell)
                    // param. It survived only because the callee unboxed with
                    // unbox_int, which is the identity on a raw int — the moment
                    // the callee did tag arithmetic instead, `$f(1, ...$rest)`
                    // read all three arguments as denormal doubles.
                    $pt = $ptypes[$pi] ?? null;
                    if ($pt !== null && $pt->kind === Type::KIND_CELL
                        && $this->isCellScalarParam($argT)) {
                        $this->lastValue = $val;
                        $this->lastValueType = 'i64';
                        $out .= $this->boxToCell($argT);
                        $val = $this->lastValue;
                    }
                    $argList .= 'i64 ' . $val;
                }
                $reg = $this->ssa->allocReg();
                $out .= '  ' . $reg . ' = call i64 @manticore_' . $this->ffiCallee($fname, $iv->args) . '(' . $argList . ")\n";
                $this->lastValue = $reg;
                $this->lastValueType = 'i64';
            } else {
                $call = new \Compile\Mir\Call($fname, $iv->args, $rt);
                $out .= $this->emitNode($call);
            }
            $out .= $this->boxToCell($rt);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        // Codegen builtins with a stdlib twin, called by NAME: the arm is an
        // ordinary call, which the builtin emitter answers inline. Fixed arity
        // only (a spread would need the pack filled against their params).
        if (!$hasSpread) {
            $twinNames = [];
            foreach ($this->builtinTwinTot as $bname => $btot) {
                if (isset($this->sigs->returnType[$bname])) { continue; }
                $breq = $this->builtinTwinReq[$bname] ?? $btot;
                if ($argc < $breq || $argc > $btot) { continue; }
                $twinNames[] = $bname;
            }
            $twinIds = [];
            foreach ($twinNames as $bname) { $twinIds[$bname] = $idMap[\strtolower($bname)]; }
            $twinId = $nameId;
            foreach ($twinNames as $bname) {
                $btot = $this->builtinTwinTot[$bname];
                $brt = $this->twinRetType($bname);
                $hitL = $this->ssa->allocLabel('dynf.bhit');
                $nextL = $this->ssa->allocLabel('dynf.bnext');
                $eq = $this->ssa->allocReg();
                $out .= '  ' . $eq . ' = icmp eq i64 ' . $twinId . ', ' . (string)$twinIds[$bname] . "\n";
                $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
                $out .= $hitL . ":\n";
                $badArg = $this->twinIncompatibleArg($bname, $iv->args);
                if ($badArg !== null) {
                    // The arm is a direct builtin call over static types: a pointer
                    // argument bound to a scalar parameter has no valid coercion
                    // (`dechex($closure)` was invalid IR). php: a TypeError.
                    $out .= $this->emitThrowIf('true', 'TypeError', $bname . '(): Argument #' . (string)($badArg[0] + 1)
                        . ' must be of type ' . $badArg[1] . ', ' . $badArg[2] . ' given');
                    $out .= '  store i64 0, ptr ' . $res . "\n";
                    $out .= '  br label %' . $endL . "\n";
                    $out .= $nextL . ":\n";
                    continue;
                }
                $out .= $this->emitNode(new \Compile\Mir\Call($bname, $iv->args, $brt));
                $out .= $this->boxToCell($brt);
                $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
                $out .= '  br label %' . $endL . "\n";
                $out .= $nextL . ":\n";
            }
        }
        // `'Class::method'` strings the module spells (or a `'Class::'` prefix a
        // runtime concat extends): a static method named by string. Its symbol
        // carries a `__`, so no function arm above reaches it. php matches both
        // halves case-insensitively and accepts a leading backslash.
        $staticArms = $hasSpread ? [] : $this->staticStringArms();
        if ($staticArms !== []) {
            $this->libcExtra['strcasecmp'] = 'declare i32 @strcasecmp(ptr, ptr)';
            $bs = $this->ssa->allocReg();
            $out .= '  ' . $bs . ' = load i8, ptr ' . $keyP . "\n";
            $isBs = $this->ssa->allocReg();
            $out .= '  ' . $isBs . ' = icmp eq i8 ' . $bs . ", 92\n";
            $keyTail = $this->ssa->allocReg();
            $out .= '  ' . $keyTail . ' = getelementptr i8, ptr ' . $keyP . ", i64 1\n";
            $keyS = $this->ssa->allocReg();
            $out .= '  ' . $keyS . ' = select i1 ' . $isBs . ', ptr ' . $keyTail . ', ptr ' . $keyP . "\n";
        }
        foreach ($staticArms as $csName => $_) {
            $csName = (string)$csName;
            $sep = \strpos($csName, '::');
            $ccls = \substr($csName, 0, $sep);
            $cm = \substr($csName, $sep + 2);
            $csSym = $this->resolveMethodClass($ccls, $cm) . '__' . $cm;
            $csPt = $this->sigs->paramTypes[$csSym] ?? null;
            if ($csPt === null || !$this->dynfArityFits($csSym, $argc) || $this->anyRefParam($csSym)
                || !$this->dynArmTypesEmittable($csPt, $iv->args)) { continue; }
            $csRt = $this->sigs->returnType[$csSym] ?? Type::cell();
            $hitL = $this->ssa->allocLabel('dynf.shit');
            $nextL = $this->ssa->allocLabel('dynf.snext');
            $cmp = $this->ssa->allocReg();
            $out .= '  ' . $cmp . ' = call i32 @strcasecmp(ptr ' . $keyS . ', ptr ' . $this->litStr($csName) . ")\n";
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i32 ' . $cmp . ", 0\n";
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            $out .= $this->emitNode(new \Compile\Mir\StaticCall_($ccls, $cm, $iv->args, $csRt));
            $out .= $this->boxToCell($csRt);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        // No arm and no table row matched: php throws, it does not answer null.
        $missL = $dynfSyms !== [] ? $this->ssa->allocLabel('dynf.miss') : '';
        if ($dynfSyms !== []) {
            $out .= $hasSpread
                ? $this->emitDynfSpreadTablePath($iv, $keyP, $res, $endL, $dynfSyms, $fixedRegs, $spreadArr, $missL)
                : $this->emitDynfTablePath($iv, $keyP, $res, $endL, $dynfSyms, $missL);
            $out .= '  br label %' . $endL . "\n";
            $out .= $missL . ":\n";
        }
        $nameNode = $this->dynCalleePure($iv->callee)
            ? $iv->callee
            : new \Compile\Mir\StringConst('', Type::string_());
        $out .= $this->emitNode(new \Compile\Mir\Throw_(
            new \Compile\Mir\NewObj('Error', [
                new \Compile\Mir\Concat(
                    new \Compile\Mir\Concat(
                        new \Compile\Mir\StringConst('Call to undefined function ', Type::string_()),
                        $nameNode),
                    new \Compile\Mir\StringConst('()', Type::string_())),
                new \Compile\Mir\IntConst(0, Type::int_()),
                new \Compile\Mir\NullConst(Type::obj('Throwable')),
            ], Type::obj('Error')),
            Type::void(),
        ));
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        if ($iv->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }


    /** A callee that re-evaluates without side effects (only locals, literals and reads). */
    private function dynCalleePure(Node $n): bool
    {
        if ($n->kind === Node::KIND_CALL || $n->kind === Node::KIND_INVOKE || $n->kind === Node::KIND_METHOD_CALL
            || $n->kind === Node::KIND_STATIC_CALL || $n->kind === Node::KIND_NEW_OBJ || $n->kind === Node::KIND_NEW_DYN_OBJ
            || $n->kind === Node::KIND_YIELD || $n->kind === Node::KIND_INCDEC
            || $n->kind === Node::KIND_STORE_LOCAL || $n->kind === Node::KIND_STORE_ELEMENT
            || $n->kind === Node::KIND_STORE_PROPERTY || $n->kind === Node::KIND_STORE_STATIC_PROP
            || $n->kind === Node::KIND_STORE_DYN_PROP) { return false; }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if (!$this->dynCalleePure($c)) { return false; }
        }
        return true;
    }
    /**
     * The spread twin of {@see dynfThunk}: `i64 (ptr %spread, i64 %a0…)`.
     *
     * A spread arm never re-emitted the argument nodes to begin with — it builds
     * the call from the hoisted fixed values and `__mir_array_value_at` reads —
     * so it converts to a thunk cleanly. The fixed prefix rides in as CELLS (one
     * body per callee and prefix length, whatever the site's static types) and
     * the tail is read from the pack inside, which is why the pack's ELEMENT type
     * is part of the key: it is what says whether an element is already tagged.
     *
     * A by-reference parameter is refused here as it is in the arm: a spread
     * supplies it from array ELEMENTS, so there is no caller variable to bind.
     */
    private function dynfSpreadThunk(string $fname, int $numFixed, Type $spreadElem, Type $rt): string
    {
        $key = 's|' . $fname . '|' . (string)$numFixed
             . '|' . (string)$spreadElem->kind . ':' . ($spreadElem->class ?? '');
        if (isset($this->dynfThunks[$key])) { return $this->dynfThunks[$key]; }
        $tot = isset($this->sigs->paramTypes[$fname]) ? \count($this->sigs->paramTypes[$fname]) : 0;
        if ($tot < $numFixed) { return ''; }
        $bit = $this->dynfExportBit(true, $numFixed, $spreadElem);
        $params = 'ptr %ft.sp';
        for ($i = 0; $i < $numFixed; $i = $i + 1) { $params .= ', i64 %ft.a' . (string)$i; }
        if ($this->dynfImported($fname, $bit)) {
            $sym = $this->dynfExportSym($fname, $bit);
            $this->dynfThunks[$key] = $sym;
            $this->dynfExtraBodies .= 'declare i64 @' . $sym . '(' . $params . ")\n\n";
            return $sym;
        }
        $exported = $this->dynfExporting($fname, $bit);
        $sym = $exported ? $this->dynfExportSym($fname, $bit)
            : $this->mirHelperSym($this->keyedHelperName('__mir_dynfs_', $key));
        $this->dynfThunks[$key] = $sym;

        $oldSsa = $this->ssa;
        $oldLocals = $this->locals;
        $oldCf = $this->cf;
        $oldArena = $this->arena;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldCellProv = $this->cellProv;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;

        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = $sym;
        $this->locals = new LocalSlots();
        $this->cf = new ControlFlow();
        $this->arena = new ArenaContext();
        $ehSaved = $this->ehHelperBegin();

        // The pack goes on as a spread of an ordinary call, so the callee's own
        // spread lowering binds it: a short pack takes the defaults, a variadic
        // tail collects the rest and string keys bind by name — reading element k
        // into parameter numFixed+k handed a variadic a scalar and a default 0.
        $body = '';
        $callArgs = [];
        $cellT = Type::cell();
        for ($i = 0; $i < $numFixed; $i = $i + 1) {
            $lname = '__mc_dynfs_a' . (string)$i;
            $slot = $this->ssa->allocReg();
            $body .= '  ' . $slot . " = alloca i64\n";
            $body .= '  store i64 %ft.a' . (string)$i . ', ptr ' . $slot . "\n";
            $callArgs[] = new LoadLocal($lname, $cellT);
            $this->locals->slots[$lname] = $slot;
        }
        $packT = Type::vec($spreadElem);
        $packSlot = $this->ssa->allocReg();
        $packWord = $this->ssa->allocReg();
        $body .= '  ' . $packSlot . " = alloca i64\n"
            . '  ' . $packWord . " = ptrtoint ptr %ft.sp to i64\n"
            . '  store i64 ' . $packWord . ', ptr ' . $packSlot . "\n";
        $this->locals->slots['__mc_dynfs_pack'] = $packSlot;
        $callArgs[] = new \Compile\Mir\Spread_(new LoadLocal('__mc_dynfs_pack', $packT), Type::cell());
        // A codegen builtin indexes its arguments positionally and has no spread
        // lowering; its same-named PHP body (the bootstrap rule guarantees one)
        // does, so this call goes to the body.
        $call = new Call($fname, $callArgs, $rt);
        $oldDeclined = $this->builtinDeclined;
        $this->builtinDeclined = $call;
        $body .= $this->emitNode($call);
        $this->builtinDeclined = $oldDeclined;
        $body .= $this->boxToCell($rt);
        $ret = $this->lastValue;
        $body = $this->ehHelperEnd($ehSaved, $body);
        $ehTail = $this->ehHelperTail;
        $closed = $this->irIsClosed($body . '  ret i64 ' . $ret . "\n");

        $this->ssa = $oldSsa;
        $this->locals = $oldLocals;
        $this->cf = $oldCf;
        $this->arena = $oldArena;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;

        if (!$closed) {
            unset($this->dynfThunks[$key]);
            return '';
        }
        $this->dynfExtraBodies .= 'define ' . ($exported ? '' : 'linkonce_odr ') . 'i64 @' . $sym . '(' . $params
            . ")" . " {\nentry:\n" . $body . '  ret i64 ' . $ret . "\n" . $ehTail . "}\n\n";
        return $sym;
    }

    /**
     * Which shapes the stdlib exports a thunk for, as one bit each: a fixed
     * argc 0..8 (bits 0-8), and a bare spread over an untyped (bit 9) or
     * `mixed[]` pack (bit 10) — the shapes the prelude's own `$cb(...$args)`
     * sites use. -1 = never exported; that shape keeps building its thunk in the
     * module, as every shape did before. A fixed prefix before the spread is
     * left out on purpose: each prefix length is another thunk per function,
     * and no site in the prelude has one.
     */
    private function dynfExportBit(bool $spread, int $n, ?Type $elem): int
    {
        if (!$spread) { return $n <= 8 ? $n : -1; }
        if ($elem === null || $n !== 0 || ($elem->class ?? '') !== '') { return -1; }
        if ($elem->kind === Type::KIND_UNKNOWN) { return 9; }
        if ($elem->kind === Type::KIND_CELL) { return 10; }
        return -1;
    }

    /** The external symbol of the stdlib's thunk for `$fname` at shape `$bit`. */
    private function dynfExportSym(string $fname, int $bit): string
    {
        return '__mc_sdynf' . (string)$bit . '_' . $this->mangle($fname);
    }

    /** A program's candidate whose thunk the linked stdlib already carries. */
    private function dynfImported(string $fname, int $bit): bool
    {
        return $bit >= 0 && isset($this->externFnNames[$fname])
            && ((($this->stdlibDynf[$fname] ?? 0) >> $bit) & 1) === 1;
    }

    /**
     * The stdlib's exported thunk of a builtin twin the program does not name in a
     * string literal, or ''. A name built at run time (`'str' . 'len'`) must reach
     * it too, but arming an inline arm for every twin at every dynamic site would
     * inline each builtin the program never calls ({@see collectTwinNames}); the
     * stdlib's own thunk costs one `declare`.
     */
    private function dynfTwinThunk(string $bname, int $n, bool $spread, ?Type $elem): string
    {
        $bit = $this->dynfExportBit($spread, $n, $elem);
        if ($bit < 0 || ((($this->stdlibDynf[$bname] ?? 0) >> $bit) & 1) !== 1) { return ''; }
        $sym = $this->dynfExportSym($bname, $bit);
        $key = 't|' . $bname . '|' . (string)$bit;
        if (!isset($this->dynfThunks[$key])) {
            $this->dynfThunks[$key] = $sym;
            $decl = $spread ? ['ptr'] : [];
            for ($i = 0; $i < $n; $i = $i + 1) { $decl[] = 'i64'; }
            $this->dynfExtraBodies .= 'declare i64 @' . $sym . '(' . \implode(', ', $decl) . ")\n\n";
        }
        return $sym;
    }

    /** The stdlib build emitting the thunk `$fname` at `$bit` as an export. */
    private function dynfExporting(string $fname, int $bit): bool
    {
        return $bit >= 0 && isset($this->dynfExportFns[$fname]);
    }

    /**
     * The stdlib build's exported thunks: every shape of every nameable function
     * a program could name ({@see dynfExportBit}), built by the same
     * {@see dynfThunk} / {@see dynfSpreadThunk} a call site uses, under the same
     * candidate rules (arity range, no by-reference parameter). What closed is
     * recorded in {@see $dynfExports}; the `.sig` carries it to programs, which
     * then reference these instead of building their own. The candidate SET a
     * program site matches is still decided by the program, so a name reaches
     * exactly what it reached before.
     */
    private function emitDynfExports(): void
    {
        $spreadElems = [Type::unknown(), Type::cell()];
        foreach ($this->dynfExportFns as $fname => $_) {
            $fname = (string)$fname;
            if ($this->anyRefParam($fname)) { continue; }
            $rt = $this->sigs->returnType[$fname] ?? Type::cell();
            $mask = 0;
            for ($k = 0; $k <= 8; $k = $k + 1) {
                if (!$this->dynfArityFits($fname, $k)) { continue; }
                if ($this->dynfThunk($fname, $k, $rt) === $this->dynfExportSym($fname, $k)) { $mask = $mask | (1 << $k); }
            }
            foreach ($spreadElems as $el) {
                $bit = $this->dynfExportBit(true, 0, $el);
                if ($this->dynfSpreadThunk($fname, 0, $el, $rt) === $this->dynfExportSym($fname, $bit)) {
                    $mask = $mask | (1 << $bit);
                }
            }
            if ($mask !== 0) { $this->dynfExports[$fname] = $mask; }
        }
    }

    /** @var array<int, string[]> [reg, release flavor] of the arrays the last {@see emitSpreadFill} built for its call */
    private array $spreadFillOwned = [];
    /** The {@see emitSpreadFill} caller releases what it lists in {@see $spreadFillOwned} (the function-call path). */
    private bool $spreadFillReleases = false;

    /** The one call {@see emitBuiltin} must leave to the function body ({@see dynfSpreadThunk}). */
    private ?Call $builtinDeclined = null;

    /** @var array<string, string> dispatcher key => symbol ({@see emitDynCallOutlined}) */
    private array $dyncallSyms = [];
    private int $dyncallDepth = 0;
    /** Emitting a by-value dispatcher: a by-reference callee is refused ({@see emitDynCallDispatcher}). */
    private bool $dynByValue = false;

    /**
     * A by-name call whose every argument is a plain local, as one call to a
     * dispatcher shared by every site of the same argument types.
     *
     * The inline dispatch is the whole program's: an arm for each by-reference
     * callee (sort, preg_match, …) and the name table. Spliced into each site it
     * cost ~40 arms per site, and it made a prelude body that calls a callback
     * (usort, array_map) the program's own text, so the shared-generics cache
     * never saw the same body twice. The dispatcher takes the name and the
     * address of each argument's slot: a by-reference callee binds the caller's
     * variable exactly as the inline arm did. Sites with any other argument (an
     * element or property that may be a by-reference target, a spread, a
     * reference-backed local) keep the inline dispatch. Answers '' then.
     */
    private function emitDynCallOutlined(Invoke_ $iv, string $keyP): string
    {
        if ($this->dyncallDepth > 0 || $iv->args === []) { return ''; }
        $slots = [];
        $byValue = false;
        $spread = false;
        foreach ($iv->args as $a) {
            if ($a->kind === Node::KIND_SPREAD) { $spread = true; continue; }
            if (!$this->dynPlainLocalArg($a)) { $byValue = true; }
        }
        // Only a prelude body may take the by-value form: it stands for an
        // internal function, and php calls an internal function's callback
        // with values (`usort`'s comparator gets copies, never the elements).
        // A spread call goes by value anywhere: its dispatch never binds a
        // reference (a by-reference callee is refused), so the values are all it reads.
        if ($byValue && !$spread && !$this->frameIsPreludeCode()) { return ''; }
        if ($spread) { $byValue = true; }
        $key = ($spread ? 's' : ($byValue ? 'v' : 'r')) . (string)\count($iv->args);
        $out = '';
        foreach ($iv->args as $a) {
            $key .= '|' . $a->type->exactString();
            if ($a->kind === Node::KIND_SPREAD) {
                $op = $this->asSpreadNode($a)->operand;
                $key .= '<' . $op->type->exactString();
                $out .= $this->emitNode($op);
                $out .= $this->coerceToI64();
                $slots[] = 'i64 ' . $this->lastValue;
            } elseif ($byValue) {
                $out .= $this->emitNode($a);
                $out .= $this->coerceToI64();
                $slots[] = 'i64 ' . $this->lastValue;
            } else {
                $slots[] = 'ptr ' . $this->locals->slots[$this->asLoadLocalNode($a)->name];
            }
        }
        $key .= '|' . $iv->type->exactString();
        if (!isset($this->dyncallSyms[$key])) {
            $this->dyncallSyms[$key] = $this->emitDynCallDispatcher($iv, $key, $byValue);
        }
        $args = 'ptr ' . $keyP . ', ' . $this->siteTraceArgs($iv->line, $out);
        foreach ($slots as $sl) { $args .= ', ' . $sl; }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @' . $this->dyncallSyms[$key] . '(' . $args . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        if ($iv->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }

    /**
     * `f(): Argument #N ($p) ` for argument index $pi of a USER function's by-ref parameter, '' for a
     * prelude / stdlib callee (its by-ref parameters are out-parameters).
     */
    private function byRefArgErrCtx(string $fname, int $pi): string
    {
        if (!isset($this->userFnNames[$fname])) { return ''; }
        $cut = \strpos($fname, '__');
        $display = $cut === false || $cut <= 0 ? $fname : \substr($fname, 0, $cut) . '::' . \substr($fname, $cut + 2);
        $names = $this->sigs->paramNames[$fname] ?? [];
        $argNo = $pi + 1 - (($names[0] ?? '') === 'this' ? 1 : 0);
        return $display . '(): Argument #' . (string)$argNo . ' ($' . (string)($names[$pi] ?? '') . ') ';
    }

    /** The first by-reference parameter of $fname among its first $argc, or -1: php only complains about one it passes. */
    private function firstRefParamBelow(string $fname, int $argc): int
    {
        foreach ($this->sigs->refParams[$fname] ?? [] as $i => $r) {
            if ($r && (int)$i < $argc) { return (int)$i; }
        }
        return -1;
    }

    /** `Error: f(): Argument #N ($p) must be passed by reference, value given` for $fname's parameter $idx. */
    private function emitDynRefByValueError(string $fname, int $idx): string
    {
        $pname = (string)($this->sigs->paramNames[$fname][$idx] ?? '');
        $msg = $this->dynfPublicName($fname) . '(): Argument #' . (string)($idx + 1) . ' ($' . $pname
            . ') must be passed by reference, value given';
        return $this->emitNode(new \Compile\Mir\Throw_(
            new \Compile\Mir\NewObj('Error', [
                new \Compile\Mir\StringConst($msg, Type::string_()),
                new \Compile\Mir\IntConst(0, Type::int_()),
                new \Compile\Mir\NullConst(Type::obj('Throwable')),
            ], Type::obj('Error')),
            Type::void(),
        ));
    }

    /**
     * The function being emitted is prelude code: a prelude function, or a
     * closure written inside one — those take ids from 2^53 up
     * ({@see \Compile\Mir\Passes\LowerFns::allocClosureId}). Kept apart from
     * `isPrelude`, which a closure does not carry and which also decides its
     * scope, its frame's file and parameter inference.
     */
    private function frameIsPreludeCode(): bool
    {
        if ($this->frame === null) { return false; }
        if ($this->frame->isPrelude) { return true; }
        if (!$this->frame->isClosure || !\str_starts_with($this->frame->name, '__closure_')) { return false; }
        $id = \substr($this->frame->name, \strlen('__closure_'));
        return \ctype_digit($id) && (\strlen($id) > 16 || (int)$id >= 9007199254740992);
    }

    /** A local whose slot a by-reference callee may be handed as is. */
    private function dynPlainLocalArg(Node $a): bool
    {
        if ($a->kind !== Node::KIND_LOAD_LOCAL) { return false; }
        $name = $this->asLoadLocalNode($a)->name;
        $L = $this->locals;
        return isset($L->slots[$name]) && !isset($L->refLocals[$name]) && !isset($L->captureRefs[$name])
            && !isset($L->globalBacked[$name]) && !isset($L->byRefCaptured[$name]) && !isset($L->unsetNames[$name])
            && !isset($L->aliasLocals[$name]) && !isset($L->refCellTargets[$name]) && !isset($L->ownedBoxes[$name])
            && !isset($L->byRefParamWb[$name]) && !isset($L->elemRefTargets[$name]) && !isset($L->elemRefBoxes[$name])
            && !isset($L->aliasBoxNames[$name]);
    }

    /**
     * The body behind {@see emitDynCallOutlined}: the inline dispatch over its
     * own locals — the caller's slots, or (`$byValue`) copies of the values.
     */
    private function emitDynCallDispatcher(Invoke_ $iv, string $key, bool $byValue): string
    {
        $sym = $this->mirHelperSym($this->keyedHelperName('__mir_dyncall_', $key));
        $oldSsa = $this->ssa;
        $oldLocals = $this->locals;
        $oldCf = $this->cf;
        $oldArena = $this->arena;
        $oldClassId = $this->classIdReg;
        $oldCellProv = $this->cellProv;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldRawRef = $this->rawRefCall;
        $oldSpread = $this->spreadTail;
        $oldPad = $this->lastPadArgs;
        $oldVdResult = $this->vdResult;
        $oldVdArm = $this->vdArmList;
        $oldVdArgc = $this->vdSiteArgc;
        $oldBtLine = $this->btLineOverride;
        $oldBtFile = $this->btFileOverride;
        $oldBtSsa = $this->btLineOverrideSsa;

        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = $sym;
        $this->locals = new LocalSlots();
        $this->cf = new ControlFlow();
        $this->arena = new ArenaContext();
        $ehSaved = $this->ehHelperBegin();
        $this->rawRefCall = false;
        $this->spreadTail = null;
        $this->lastPadArgs = '';
        $this->vdResult = '';
        $this->vdArmList = '';
        $this->vdSiteArgc = 0;
        $this->useSiteTraceParams();
        $this->dyncallDepth = $this->dyncallDepth + 1;
        $oldByValue = $this->dynByValue;
        $this->dynByValue = $byValue;

        $params = 'ptr %dc.name, i64 %btline, ptr %btfile';
        $nameSlot = $this->ssa->allocReg();
        $nameWord = $this->ssa->allocReg();
        $body = '  ' . $nameSlot . " = alloca i64\n"
            . '  ' . $nameWord . " = ptrtoint ptr %dc.name to i64\n"
            . '  store i64 ' . $nameWord . ', ptr ' . $nameSlot . "\n";
        $this->locals->slots['__mc_dc_name'] = $nameSlot;
        $args = [];
        foreach ($iv->args as $i => $a) {
            $ln = '__mc_dc_a' . (string)$i;
            if ($byValue) {
                $params .= ', i64 %dc.a' . (string)$i;
                $sl = $this->ssa->allocReg();
                $body .= '  ' . $sl . " = alloca i64\n  store i64 %dc.a" . (string)$i . ', ptr ' . $sl . "\n";
                $this->locals->slots[$ln] = $sl;
            } else {
                $params .= ', ptr %dc.a' . (string)$i;
                $this->locals->slots[$ln] = '%dc.a' . (string)$i;
            }
            if ($a->kind === Node::KIND_SPREAD) {
                $args[] = new \Compile\Mir\Spread_(new LoadLocal($ln, $this->asSpreadNode($a)->operand->type), $a->type);
                continue;
            }
            $args[] = new LoadLocal($ln, $a->type);
        }
        $inner = new Invoke_(new LoadLocal('__mc_dc_name', Type::string_()), $args, $iv->type);
        $inner->line = $iv->line;
        $body .= $this->emitDynFnCall($inner, '%dc.name');
        $ret = $this->lastValue;
        $body = $this->ehHelperEnd($ehSaved, $body);
        $ehTail = $this->ehHelperTail;

        $this->dyncallDepth = $this->dyncallDepth - 1;
        $this->dynByValue = $oldByValue;
        $this->btLineOverride = $oldBtLine;
        $this->btFileOverride = $oldBtFile;
        $this->btLineOverrideSsa = $oldBtSsa;
        $this->rawRefCall = $oldRawRef;
        $this->spreadTail = $oldSpread;
        $this->lastPadArgs = $oldPad;
        $this->vdResult = $oldVdResult;
        $this->vdArmList = $oldVdArm;
        $this->vdSiteArgc = $oldVdArgc;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->ssa = $oldSsa;
        $this->locals = $oldLocals;
        $this->cf = $oldCf;
        $this->arena = $oldArena;
        $this->classIdReg = $oldClassId;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;

        $this->dynfExtraBodies .= 'define linkonce_odr i64 @' . $sym . '(' . $params
            . ")" . " {\nentry:\n" . $body . '  ret i64 ' . $ret . "\n" . $ehTail . "}\n\n";
        return $sym;
    }

    /**
     * The table half of a spread dynamic-name call. The fixed prefix was hoisted
     * before the arms (it has to dominate every one of them), so nothing is
     * re-evaluated here — only boxed, and only on the path where no arm fired.
     *
     * @param string[]              $fixedRegs hoisted fixed-prefix values
     * @param array<string, string> $syms      candidate name => thunk symbol
     */
    private function emitDynfSpreadTablePath(Invoke_ $iv, string $keyP, string $res, string $endL, array $syms, array $fixedRegs, string $spreadArr, string $missL): string
    {
        $this->dynfExtraBodies .= $this->dynfLookupFn();
        $pair = $this->dynfTable($syms);
        $out = '';
        $argList = 'ptr ' . $spreadArr;
        foreach ($fixedRegs as $i => $r) {
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            $out .= $this->boxToCell($iv->args[$i]->type, $iv->args[$i]);
            $argList .= ', i64 ' . $this->lastValue;
        }
        $fn = $this->ssa->allocReg();
        $out .= '  ' . $fn . ' = call ptr @__mc_dynf_lookup(ptr ' . $keyP
              . ', ptr ' . $pair[0] . ', i64 ' . (string)$pair[1] . ")\n";
        $hit = $this->ssa->allocReg();
        $out .= '  ' . $hit . ' = icmp ne ptr ' . $fn . ", null\n";
        $callL = $this->ssa->allocLabel('dynf.stab');
        $out .= '  br i1 ' . $hit . ', label %' . $callL . ', label %' . $missL . "\n";
        $out .= $callL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 ' . $fn . '(' . $argList . ")\n";
        $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
        return $out;
    }

    /**
     * The table half of a dynamic function-name call: evaluate the arguments
     * ONCE, probe the row array, and call whatever thunk came back.
     *
     * Reached only after every inline arm missed, so a hit here cannot double an
     * argument's side effects. A miss leaves the result slot at the 0 the entry
     * stored, which is what the all-miss chain did too.
     *
     * @param array<string, string> $syms candidate name => thunk symbol
     */
    private function emitDynfTablePath(Invoke_ $iv, string $keyP, string $res, string $endL, array $syms, string $missL): string
    {
        $this->dynfExtraBodies .= $this->dynfBsearchFn();
        $pair = $this->dynfTable($syms);
        $out = '';
        $argRegs = [];
        foreach ($iv->args as $a) {
            $out .= $this->emitNode($a);
            // The uniform ABI is CELLS — one thunk per callee then serves every
            // site, whatever the static types are here. The node rides along so
            // the box carries the right rc flavor.
            $out .= $this->boxToCell($a->type, $a);
            $argRegs[] = $this->lastValue;
        }
        $out .= $this->dynfCachedRow($keyP, $pair[0], (string)$pair[1], $trow);
        $hit = $this->ssa->allocReg();
        $out .= '  ' . $hit . ' = icmp ne ptr ' . $trow . ", null\n";
        $callL = $this->ssa->allocLabel('dynf.tab');
        $out .= '  br i1 ' . $hit . ', label %' . $callL . ', label %' . $missL . "\n";
        $out .= $callL . ":\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = getelementptr i8, ptr ' . $trow . ", i64 8\n";
        $fn = $this->ssa->allocReg();
        $out .= '  ' . $fn . ' = load ptr, ptr ' . $fp . "\n";
        $argList = '';
        foreach ($argRegs as $i => $r) {
            $argList .= ($i > 0 ? ', ' : '') . 'i64 ' . $r;
        }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 ' . $fn . '(' . $argList . ")\n";
        $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
        return $out;
    }

    private function twinRetType(string $bname): Type
    {
        return match (\strtolower($this->builtinTwinRet[$bname] ?? '')) {
            'bool' => Type::bool_(), 'int' => Type::int_(), 'float' => Type::float_(),
            'string' => Type::string_(), default => Type::cell(),
        };
    }

    /** Below this many table-eligible candidates the chain is the smaller IR:
     *  a table costs its rows plus a lookup call and a branch, and pays only
     *  when it replaces several `strcmp` blocks. */
    private const DYNF_TABLE_MIN = 4;

    /**
     * `ptr @__mc_dynf_lookup(ptr name, ptr rows, i64 count)` — the generic probe
     * over a `{ ptr name, ptr fn }` row array, emitted once per module.
     *
     * A binary search: every row table is sorted by lower-cased name ({@see dynfTable},
     * {@see newDynTable}). A miss answers null, which is the chain's own semantics: a
     * candidate set is keyed by NAME, so at most one row can match.
     */
    private function dynfLookupFn(): string
    {
        if ($this->dynfLookupEmitted) { return ''; }
        $this->dynfLookupEmitted = true;
        $out = $this->dynfBsearchFn() . "define linkonce_odr ptr @__mc_dynf_lookup(ptr %name, ptr %rows, i64 %cnt) {\nentry:\n";
        $out .= "  %row = call ptr @__mc_dynf_bsearch(ptr %name, ptr %rows, i64 %cnt)\n";
        $out .= "  %z = icmp eq ptr %row, null\n";
        $out .= "  br i1 %z, label %miss, label %hit\n";
        $out .= "hit:\n";
        $out .= "  %fp = getelementptr i8, ptr %row, i64 8\n";
        $out .= "  %fv = load ptr, ptr %fp\n";
        $out .= "  ret ptr %fv\n";
        $out .= "miss:\n  ret ptr null\n}\n\n";
        return $out;
    }

    /**
     * Name table over every nameable function and builtin twin: [rows symbol,
     * count, lowercase name => id]; `<rows symbol>.n` holds the count.
     *
     * An id is a hash of the NAME, never a position: a position shifts with every
     * function the program adds, and the ids are inlined into the arms of every
     * by-name call — prelude bodies included, which must read the same in every
     * program. Never 0 (the miss row answers 0); a collision re-salts.
     */
    private function dynfIdTable(): array
    {
        if ($this->dynfIdTab !== null) { return $this->dynfIdTab; }
        $names = [];
        foreach ($this->sigs->returnType as $fname => $_) {
            if ($this->dynfNameable($fname)) { $names[\strtolower($this->dynfPublicName($fname))] = $this->dynfPublicName($fname); }
        }
        foreach ($this->builtinTwinTot as $bname => $_) { $names[\strtolower($bname)] = $bname; }
        \ksort($names, SORT_STRING);
        $this->dynfExtraBodies .= $this->dynfBsearchFn();
        $ids = [];
        /** @var array<int, bool> */
        $taken = [];
        $rows = [];
        foreach ($names as $lc => $pub) {
            $salt = '';
            $id = $this->fnvHash64($lc) & 0x7FFFFFFFFFFFFFFF;
            while ($id === 0 || isset($taken[$id])) {
                $salt = $salt . '#';
                $id = $this->fnvHash64($lc . $salt) & 0x7FFFFFFFFFFFFFFF;
            }
            $taken[$id] = true;
            $ids[$lc] = $id;
            $rows[] = '{ ptr, ptr } { ptr ' . $this->litStr($pub) . ', ptr inttoptr (i64 ' . (string)$id . ' to ptr) }';
        }
        $tsym = '@.dynf.ids.' . $this->mirHelperSym('0');
        $this->dynfExtraBodies .= $tsym . ' = linkonce_odr constant [' . (string)\count($rows) . ' x { ptr, ptr }] [' . \implode(', ', $rows) . "]\n";
        $this->dynfExtraBodies .= $tsym . '.n = linkonce_odr constant i64 ' . (string)\count($rows) . "\n\n";
        $this->dynfIdTab = [$tsym, \count($rows), $ids];
        return $this->dynfIdTab;
    }

    private function dynfZeroSym(): string
    {
        $sym = '@.dynf.zero.' . $this->mirHelperSym('0');
        if (!$this->dynfZeroEmitted) {
            $this->dynfZeroEmitted = true;
            $this->dynfExtraBodies .= $sym . " = linkonce_odr constant [2 x ptr] zeroinitializer\n\n";
        }
        return $sym;
    }

    /**
     * Per-call-site inline cache over a sorted `{ name, value }` row table:
     * the row of the last name resolved here, re-validated against its NAME
     * (content, not pointer: a freed string's address may be reused). Sets
     * $rowReg to the row pointer, null on a miss (misses are not cached).
     * The cache global is `internal`: never shared across call sites or modules.
     */
    private function dynfCachedRow(string $keyP, string $tsym, string $count, ?string &$rowReg): string
    {
        $this->dynfExtraBodies .= $this->dynfBsearchFn() . $this->dynfIcmpFn();
        // Named by the function holding the site and the site's ordinal in it: a
        // module-wide sequence renamed every later cache whenever one site was added.
        $owner = $this->cellSinkFnOverride ?? $this->frame->name;
        $nth = $this->dynfCacheSeqByFn[$owner] ?? 0;
        $this->dynfCacheSeqByFn[$owner] = $nth + 1;
        $cg = '@.dynf.rc.' . $this->mirHelperSym($this->keyedHelperName('', $owner . '#' . (string)$nth));
        $this->dynfCacheSeq = $this->dynfCacheSeq + 1;
        $this->dynfExtraBodies .= $cg . " = internal global ptr null\n\n";
        $crow = $this->ssa->allocReg();
        $out = '  ' . $crow . ' = load ptr, ptr ' . $cg . "\n";
        $has = $this->ssa->allocReg();
        $out .= '  ' . $has . ' = icmp ne ptr ' . $crow . ", null\n";
        $headL = $this->ssa->allocLabel('dynf.chead');
        $chkL = $this->ssa->allocLabel('dynf.cchk');
        $slowL = $this->ssa->allocLabel('dynf.cslow');
        $joinL = $this->ssa->allocLabel('dynf.cjoin');
        $out .= '  br label %' . $headL . "\n" . $headL . ":\n";
        $out .= '  br i1 ' . $has . ', label %' . $chkL . ', label %' . $slowL . "\n";
        $out .= $chkL . ":\n";
        $cnp = $this->ssa->allocReg();
        $out .= '  ' . $cnp . ' = load ptr, ptr ' . $crow . "\n";
        $ccmp = $this->ssa->allocReg();
        $out .= '  ' . $ccmp . ' = call i32 @__mc_dynf_icmp(ptr ' . $keyP . ', ptr ' . $cnp . ")\n";
        $ceq = $this->ssa->allocReg();
        $out .= '  ' . $ceq . ' = icmp eq i32 ' . $ccmp . ", 0\n";
        $out .= '  br i1 ' . $ceq . ', label %' . $joinL . ', label %' . $slowL . "\n";
        $out .= $slowL . ":\n";
        $srow = $this->ssa->allocReg();
        $out .= '  ' . $srow . ' = call ptr @__mc_dynf_bsearch(ptr ' . $keyP . ', ptr ' . $tsym . ', i64 ' . $count . ")\n";
        $out .= '  store ptr ' . $srow . ', ptr ' . $cg . "\n";
        $out .= '  br label %' . $joinL . "\n" . $joinL . ":\n";
        $rowReg = $this->ssa->allocReg();
        $out .= '  ' . $rowReg . ' = phi ptr [ ' . $crow . ', %' . $chkL . ' ], [ ' . $srow . ', %' . $slowL . " ]\n";
        return $out;
    }

    /** ASCII case-insensitive strcmp (lowercase order, matching the table sort); cheaper than libc strcasecmp, which is locale-aware. */
    private function dynfIcmpFn(): string
    {
        if ($this->dynfIcmpEmitted) { return ''; }
        $this->dynfIcmpEmitted = true;
        $out = "define linkonce_odr i32 @__mc_dynf_icmp(ptr %a, ptr %b) {\nentry:\n  br label %loop\n";
        $out .= "loop:\n";
        $out .= "  %i = phi i64 [ 0, %entry ], [ %i1, %next ]\n";
        $out .= "  %pa = getelementptr i8, ptr %a, i64 %i\n  %pb = getelementptr i8, ptr %b, i64 %i\n";
        $out .= "  %ca = load i8, ptr %pa\n  %cb = load i8, ptr %pb\n";
        $out .= "  %ua = sub i8 %ca, 65\n  %ia = icmp ult i8 %ua, 26\n  %oa = or i8 %ca, 32\n  %la = select i1 %ia, i8 %oa, i8 %ca\n";
        $out .= "  %ub = sub i8 %cb, 65\n  %ib = icmp ult i8 %ub, 26\n  %ob = or i8 %cb, 32\n  %lb = select i1 %ib, i8 %ob, i8 %cb\n";
        $out .= "  %ne = icmp ne i8 %la, %lb\n  br i1 %ne, label %diff, label %same\n";
        $out .= "same:\n  %z = icmp eq i8 %la, 0\n  br i1 %z, label %eq, label %next\n";
        $out .= "next:\n  %i1 = add i64 %i, 1\n  br label %loop\n";
        $out .= "eq:\n  ret i32 0\n";
        $out .= "diff:\n  %wa = zext i8 %la to i32\n  %wb = zext i8 %lb to i32\n  %d = sub i32 %wa, %wb\n  ret i32 %d\n}\n\n";
        return $out;
    }

    /** Binary search over rows sorted by lowercased-strcmp order, probed with strcasecmp (php function names are case-insensitive); a miss answers null. */
    private function dynfBsearchFn(): string
    {
        if ($this->dynfBsearchEmitted) { return ''; }
        $this->dynfBsearchEmitted = true;
        $this->libcExtra['strcasecmp'] = 'declare i32 @strcasecmp(ptr, ptr)';
        $out = $this->dynfIcmpFn() . "define linkonce_odr ptr @__mc_dynf_bsearch(ptr %name, ptr %rows, i64 %cnt) {\nentry:\n";
        $out .= "  br label %loop\n";
        $out .= "loop:\n";
        $out .= "  %lo = phi i64 [ 0, %entry ], [ %lo2, %cont ]\n";
        $out .= "  %hi = phi i64 [ %cnt, %entry ], [ %hi2, %cont ]\n";
        $out .= "  %more = icmp ult i64 %lo, %hi\n";
        $out .= "  br i1 %more, label %probe, label %miss\n";
        $out .= "probe:\n";
        $out .= "  %span = sub i64 %hi, %lo\n";
        $out .= "  %half = lshr i64 %span, 1\n";
        $out .= "  %mid = add i64 %lo, %half\n";
        $out .= "  %off = mul i64 %mid, 16\n";
        $out .= "  %row = getelementptr i8, ptr %rows, i64 %off\n";
        $out .= "  %np = load ptr, ptr %row\n";
        $out .= "  %cmp = call i32 @__mc_dynf_icmp(ptr %name, ptr %np)\n";
        $out .= "  %eq = icmp eq i32 %cmp, 0\n";
        $out .= "  br i1 %eq, label %hit, label %cont\n";
        $out .= "cont:\n";
        $out .= "  %lt = icmp slt i32 %cmp, 0\n";
        $out .= "  %mid1 = add i64 %mid, 1\n";
        $out .= "  %lo2 = select i1 %lt, i64 %lo, i64 %mid1\n";
        $out .= "  %hi2 = select i1 %lt, i64 %mid, i64 %hi\n";
        $out .= "  br label %loop\n";
        $out .= "hit:\n";
        $out .= "  ret ptr %row\n";
        $out .= "miss:\n  ret ptr null\n}\n\n";
        return $out;
    }

    /**
     * The uniform `i64 (i64…)` thunk for one dynamic-name candidate, or '' when
     * this candidate cannot have one.
     *
     * The chain's arm re-emits the site's argument NODES per candidate, which is
     * what makes a by-ref parameter work — `emitCall` sees the caller's slot. A
     * thunk cannot: it is handed values. So a by-ref candidate never gets one and
     * keeps its inline arm; here the arguments arrive as `i64` parameters, are
     * parked in ordinary slots, and the call is built from LOADS of those slots —
     * so every coercion, default and cell-boxing decision stays exactly where it
     * was, in `emitCall`, against the SITE's argument types.
     *
     * KEYED ON CALLEE + ARGC ONLY, because the arguments ride in as CELLS: the
     * caller boxes, the thunk's loads are cell-typed, and `emitCall` unboxes into
     * each parameter exactly as it does for any `mixed` value handed to a typed
     * one. That is what makes a single thunk serve EVERY site — keying on the
     * site's argument types instead produced one thunk per shape, and those
     * bodies cost as much as the chain blocks they replaced (measured on t1:
     * 1510 thunks, module 14.88 -> 14.85 MB, i.e. a wash). The symbol carries the
     * module token, so a `linkonce_odr` body never coalesces with a different
     * module's different body — except a stdlib callee's, which the stdlib
     * exports once under a fixed name ({@see emitDynfExports}).
     */
    /**
     * php's TypeError for an array / non-Stringable object handed to a `string` parameter of a function called by
     * runtime name: the thunk's cell arguments reach the string cast, which would convert instead of refusing.
     * Stdlib thunks only (the stdlib defines the checker): a user function's message carries a call site this cannot name.
     */
    private function dynStringArgGuard(string $fname, int $ci, string $pname): string
    {
        if (!$this->emitLibrary) { return ''; }
        $msg = \ltrim($fname, '\\') . '(): Argument #' . (string)($ci + 1) . ' ($' . $pname . ') must be of type string, ';
        return $this->emitNode(new Call('__mc_dyn_str_arg', [
            new LoadLocal('__mc_dynft_a' . (string)$ci, Type::cell()),
            new \Compile\Mir\StringConst($msg, Type::string_()),
        ], Type::void()));
    }

    private function dynfThunk(string $fname, int $argc, Type $rt): string
    {
        $key = $fname . '|' . (string)$argc;
        if (isset($this->dynfThunks[$key])) { return $this->dynfThunks[$key]; }
        $bit = $this->dynfExportBit(false, $argc, null);
        if ($this->dynfImported($fname, $bit)) {
            $sym = $this->dynfExportSym($fname, $bit);
            $this->dynfThunks[$key] = $sym;
            $decl = [];
            for ($i = 0; $i < $argc; $i = $i + 1) { $decl[] = 'i64'; }
            $this->dynfExtraBodies .= 'declare i64 @' . $sym . '(' . \implode(', ', $decl) . ")\n\n";
            return $sym;
        }
        $exported = $this->dynfExporting($fname, $bit);
        $sym = $exported ? $this->dynfExportSym($fname, $bit)
            : $this->mirHelperSym($this->keyedHelperName('__mir_dynft_', $key));
        // Registered BEFORE the body is built, for the reason dynmChainFn gives:
        // a half-built registry is the one state that emits two bodies for one
        // symbol. Removed again below if the body turns out not to be closed.
        $this->dynfThunks[$key] = $sym;

        $oldSsa = $this->ssa;
        $oldLocals = $this->locals;
        $oldCf = $this->cf;
        $oldArena = $this->arena;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldCellProv = $this->cellProv;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;

        $this->ssa = new SsaBuilder();
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = $sym;
        $this->locals = new LocalSlots();
        $this->cf = new ControlFlow();
        $this->arena = new ArenaContext();
        $ehSaved = $this->ehHelperBegin();

        $params = '';
        $body = '';
        $callArgs = [];
        $cellT = Type::cell();
        for ($i = 0; $i < $argc; $i = $i + 1) {
            $p = '%ft.a' . (string)$i;
            $params .= ($i > 0 ? ', ' : '') . 'i64 ' . $p;
            $slot = $this->ssa->allocReg();
            $body .= '  ' . $slot . " = alloca i64\n";
            $body .= '  store i64 ' . $p . ', ptr ' . $slot . "\n";
            $lname = '__mc_dynft_a' . (string)$i;
            $this->locals->slots[$lname] = $slot;
            $callArgs[] = new LoadLocal($lname, $cellT);
        }
        // The thunk's arguments are CELLS and no TypeCheck pass runs over its body, so
        // a string parameter must be fed the way a direct call feeds it (TypeCheck
        // wraps the cell in a string cast): an object or array otherwise reached the
        // callee as a raw word read as string bytes.
        $thunkPts = $this->sigs->paramTypes[$fname] ?? [];
        foreach ($callArgs as $ci => $ca) {
            $tp = $thunkPts[$ci] ?? null;
            if ($tp === null || $tp->kind !== Type::KIND_STRING) { continue; }
            $pname = $this->sigs->paramNames[$fname][$ci] ?? null;
            if ($pname !== null) { $body .= $this->dynStringArgGuard($fname, $ci, (string)$pname); }
            $cast = new \Compile\Mir\Cast('string', $ca, Type::string_());
            $cast->keepNull = true;
            $callArgs[$ci] = $cast;
        }
        if ($this->cellPackVariadic($fname)) {
            $vi = \count($this->sigs->paramTypes[$fname]) - 1;
            $elems = [];
            for ($i = $vi; $i < $argc; $i = $i + 1) { $elems[] = new ArrayElement_(null, $callArgs[$i]); }
            $callArgs = \array_slice($callArgs, 0, $vi);
            $callArgs[] = new ArrayLit($elems, Type::unknown());
        }
        $body .= $this->emitNode(new Call($fname, $callArgs, $rt));
        $body .= $this->boxToCell($rt);
        $ret = $this->lastValue;
        $body = $this->ehHelperEnd($ehSaved, $body);
        $ehTail = $this->ehHelperTail;
        $closed = $this->irIsClosed($body . '  ret i64 ' . $ret . "\n");

        $this->ssa = $oldSsa;
        $this->locals = $oldLocals;
        $this->cf = $oldCf;
        $this->arena = $oldArena;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;

        if (!$closed) {
            unset($this->dynfThunks[$key]);
            return '';
        }
        $this->dynfExtraBodies .= 'define ' . ($exported ? '' : 'linkonce_odr ') . 'i64 @' . $sym . '(' . $params
            . ")" . " {\nentry:\n" . $body . '  ret i64 ' . $ret . "\n" . $ehTail . "}\n\n";
        return $sym;
    }

    /**
     * The `{ ptr name, ptr thunk }` row array for one candidate set.
     *
     * @param array<string, string> $clean candidate name => thunk symbol
     * @return array{string, int} [row-array symbol, row count]
     */
    private function dynfTable(array $clean): array
    {
        // The runtime lookup is a binary search: rows ordered by the spelling a caller types.
        \uksort($clean, fn(string $a, string $b): int => \strcmp(\strtolower($this->dynfPublicName($a)), \strtolower($this->dynfPublicName($b))));
        $key = '';
        foreach ($clean as $fname => $sym) { $key .= $fname . '=' . $sym . '|'; }
        if (isset($this->dynfTables[$key])) { return $this->dynfTables[$key]; }
        $rows = [];
        foreach ($clean as $fname => $sym) {
            // A caller may hand a bare helper symbol or one that already carries
            // its '@' — the method side's per-name helpers come pre-qualified.
            $fp = $sym[0] === '@' ? $sym : '@' . $sym;
            $rows[] = '{ ptr, ptr } { ptr ' . $this->litStr($this->dynfPublicName($fname)) . ', ptr ' . $fp . ' }';
        }
        $n = \count($rows);
        $tsym = '@.dynf.rows.' . $this->mirHelperSym($this->keyedHelperName('', $key));
        $this->dynfExtraBodies .= $tsym . ' = linkonce_odr constant [' . (string)$n
            . ' x { ptr, ptr }] [' . \implode(', ', $rows) . "]\n\n";
        $this->dynfTables[$key] = [$tsym, $n];
        return [$tsym, $n];
    }

    /**
     * Whether a dynamic-name dispatch arm for a candidate with `$ptypes` can be
     * emitted at all against these argument nodes. Only the float-vs-pointer
     * pairing is rejected: every other kind rides an i64 carrier, so the existing
     * coercions produce verifiable IR even when the pairing is nonsense (the arm
     * is unreachable at runtime either way). A CELL / UNKNOWN on either side says
     * nothing statically and always stays.
     *
     * @param Type[] $ptypes
     * @param Node[] $args
     */
    private function dynArmTypesEmittable(array $ptypes, array $args): bool
    {
        foreach ($args as $i => $a) {
            $pt = $ptypes[$i] ?? null;
            if ($pt === null) { continue; }
            $ak = $a->type->kind;
            $pk = $pt->kind;
            if ($ak === Type::KIND_FLOAT && $this->isPtrCarrierKind($pk)) { return false; }
            if ($pk === Type::KIND_FLOAT && $this->isPtrCarrierKind($ak)) { return false; }
        }
        return true;
    }

    /**
     * A twin arm emits a DIRECT builtin call over the site's static argument
     * types, so a pointer-carried argument (closure, object, array, string)
     * bound to a scalar-hinted twin parameter would be coerced from the wrong
     * carrier (`dechex($closure)` read the pointer as an i64 operand: invalid
     * IR). Answers [argIndex, expectedHint, givenTypeName] for the first such
     * argument, or null when the arm can be a plain call.
     *
     * @param Node[] $args
     * @return array{0:int,1:string,2:string}|null
     */
    private function twinIncompatibleArg(string $bname, array $args): ?array
    {
        $hints = $this->builtinTwinParams[$bname] ?? [];
        foreach ($args as $i => $a) {
            $hint = $hints[$i] ?? '';
            $k = $a->type->kind;
            if (!$this->isPtrCarrierKind($k)) { continue; }
            $bad = $hint === 'int' || $hint === 'float' || $hint === 'bool'
                || ($hint === 'string' && $k !== Type::KIND_STRING);
            if (!$bad) { continue; }
            $given = $k === Type::KIND_CLOSURE ? 'Closure'
                : ($k === Type::KIND_ARRAY ? 'array' : ($k === Type::KIND_STRING ? 'string' : ($a->type->class ?? 'object')));
            return [(int)$i, $hint, $given];
        }
        return null;
    }

    /** A kind whose LLVM carrier is a pointer rather than a plain i64/double. */
    private function isPtrCarrierKind(string $kind): bool
    {
        return $kind === Type::KIND_STRING || $kind === Type::KIND_ARRAY
            || $kind === Type::KIND_OBJ || $kind === Type::KIND_CLOSURE;
    }

    private function emitInvoke(Invoke_ $n): string
    {
        $iv = $n;
        // `$o->$m(args)` parses as Invoke(DynProp): the callee is not a value to
        // invoke but a dynamic METHOD reference. Dispatch on the runtime method
        // name against the receiver class's methods.
        if ($iv->callee instanceof DynProp_) {
            // Pass the callee as a DynProp_-typed arg: reading `->object`/`->name`
            // off the base-Node `$iv->callee` resolves by the WRONG offset under
            // the native self-build (Node has neither field), so a typed param is
            // load-bearing here.
            return $this->emitDynMethodCall($iv->callee, $iv);
        }
        // A string-typed callee names a FREE FUNCTION at runtime (`$f = "strlen";
        // $f(...)`, or call_user_func with a runtime name). Dispatch on the name
        // against the module's arity-compatible user functions.
        if ($iv->callee->type->kind === Type::KIND_STRING) {
            return $this->emitDynFnCall($iv);
        }
        $fn = $iv->callee->type->class ?? '';
        // An invokable object: `$obj(...)` on a real class with __invoke
        // reroutes to `$obj->__invoke(...)` (closures keep the struct path).
        if ($fn !== '' && isset($this->classes[$fn])
            && $this->resolveMethodClass($fn, '__invoke') !== '') {
            $call = new \Compile\Mir\MethodCall_($iv->callee, '__invoke',
                $this->packDynVariadicArgs($iv->callee, '__invoke', $iv->args), $n->type);
            $call->srcArgc = \count($iv->args);
            return $this->emitMethodCall($call);
        }
        // An ERASED callee — a `mixed`/`callable` param, an element read out of a
        // vec[cell], a static-prop slot. The value is NaN-boxed, so the struct
        // path's bare inttoptr called through the TAG BITS (segfault), and a
        // function-NAME string held in the same slot never reached the by-name
        // dispatch at all. Decide on the runtime tag instead.
        $ck = $iv->callee->type->kind;
        // A `callable` slot (KIND_CLOSURE) may hold a callable ARRAY or an
        // invokable object as well as a closure env: classify it like an
        // erased value.
        if ($ck === Type::KIND_CELL || $ck === Type::KIND_UNKNOWN || $ck === Type::KIND_CLOSURE
            || $iv->callee->type->isArray()) {
            return $this->emitErasedInvoke($n);
        }
        // The closure struct is the env: the __closure fn unpacks its own
        // captures from it (slot 1+), so the call passes only `env + args`.
        $out = $this->emitNode($iv->callee);
        // A `mixed`/`cell` callee (e.g. `AsyncHook::readable(): mixed` returning
        // a closure) still carries NaN-box TAG BITS in its i64 slot — those must
        // be masked off before we treat the value as a struct pointer. Missing
        // this mask reads the fn ptr from a tagged address → SIGSEGV on the very
        // first indirect call (the "transparent I/O" AsyncHook path). Concrete
        // `Closure`/object-typed callees are already stored as raw pointers, so
        // they don't need the mask; only untype-erased slots do.
        $ck = $iv->callee->type->kind;
        if ($ck === Type::KIND_CELL || $ck === Type::KIND_UNKNOWN) {
            $out .= $this->coerceToI64();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = and i64 ' . $this->lastValue . ", 281474976710655\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
        }
        $out .= $this->coerceToPtr();
        $env = $this->lastValue;
        // A closure LITERAL callee (`(function () use ($x) {…})()`) is a fresh +1
        // nobody else binds, and so is a conditional's (`($cb ?? $default)()` retains
        // the arm it picked) or a call's: give it back once the call returns. A generator
        // closure holds its own env in the frame ({@see EmitLlvmGenerator}), so it is no exception.
        $owned = $iv->callee->kind === Node::KIND_CLOSURE || $this->condOwnsResult($iv->callee)
            || $this->calleeIsOwnedCall($iv->callee);
        if (!$owned && !$this->invokeHoldsCallee($iv)) {
            return $out . $this->emitClosureStructInvoke($n, $env);
        }
        $this->rt->needsClosureRc = true;
        if (!$owned) { $out .= '  call void @__mir_closure_retain(ptr ' . $env . ")\n"; }
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = ptrtoint ptr ' . $env . " to i64\n";
        $list = $this->ehTmpPush($w, 'closure');
        $call = $this->emitClosureStructInvoke($n, $env);
        $out .= $list === '' ? $call : $list . $this->ehTmpMarkCalls($call) . $this->ehTmpPop(1);
        return $out . '  call void @__mir_closure_release(ptr ' . $env . ")\n";
    }

    /**
     * Must the call site keep a BORROWED callee alive? The body holds its own env
     * ({@see \Compile\Mir\ClosureEnvHold}); what is left is an argument that may drop
     * the callee before the body is entered (`$cb(reset())`), and a by-ref return,
     * whose address is read out of the env after the body is done with it.
     */
    private function invokeHoldsCallee(Invoke_ $iv): bool
    {
        if (\Compile\Mir\ClosureEnvHold::argsRunCode($iv->args)) { return true; }
        $fn = $iv->callee->type->class ?? '';
        return $fn !== '' && isset($this->closureCaptures[$fn])
            ? ($this->sigs->returnsByRef[$fn] ?? false) : $this->anyClosureReturnsByRef();
    }

    /** Whether the frame of `$n` (an invoke) may list its callee as a call temp ({@see EmitLlvmExceptions::ehTmpPush}). */
    private function invokeMayHoldCallee(Invoke_ $n): bool
    {
        return $n->callee->kind !== Node::KIND_LOAD_LOCAL || $this->invokeHoldsCallee($n);
    }

    /**
     * `$cb(args)` with `$cb` an erased (cell / unknown) slot. One evaluation of
     * the callee, then a branch on its cell tag: a STRING cell (tag 4) is a
     * function name → the by-name dispatch; anything else is a closure struct
     * whose payload is masked out of the box. Both arms leave a boxed cell, so
     * the merged result matches the invoke's inferred cell type.
     */
    /**
     * `$erased->__invoke(...)` while some class defines `__invoke`: a Closure env
     * (tag 8, no RC magic at -8) is called through its struct; anything else keeps
     * the ordinary method dispatch (and its errors), over the receiver evaluated
     * once into a scratch local.
     */
    private function emitErasedExplicitInvoke(Node $n, \Compile\Mir\MethodCall_ $mc): string
    {
        $out = $this->emitNode($mc->object);
        $out .= $this->coerceToI64();
        $raw = $this->lastValue;
        $out .= $this->cellTagIr($raw);
        $tag = $this->cellTagReg;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $chkL = $this->ssa->allocLabel('exinv.chk');
        $magL = $this->ssa->allocLabel('exinv.mag');
        $closL = $this->ssa->allocLabel('exinv.clos');
        $oldL = $this->ssa->allocLabel('exinv.old');
        $endL = $this->ssa->allocLabel('exinv.end');
        $isObj = $this->ssa->allocReg();
        $out .= '  ' . $isObj . ' = icmp eq i64 ' . $tag . ", 8\n";
        $out .= '  br i1 ' . $isObj . ', label %' . $chkL . ', label %' . $oldL . "\n";
        $out .= $chkL . ":\n";
        $pw = $this->ssa->allocReg();
        $out .= '  ' . $pw . ' = and i64 ' . $raw . ", 281474976710655\n";
        $out .= $this->plausiblePtrIr($pw);
        $out .= '  br i1 ' . $this->plausiblePtrReg . ', label %' . $magL . ', label %' . $oldL . "\n";
        $out .= $magL . ":\n";
        $struct = $this->ssa->allocReg();
        $out .= '  ' . $struct . ' = inttoptr i64 ' . $pw . " to ptr\n";
        $mp = $this->ssa->allocReg();
        $out .= '  ' . $mp . ' = getelementptr inbounds i8, ptr ' . $struct . ", i64 -8\n";
        $mw = $this->ssa->allocReg();
        $out .= '  ' . $mw . ' = load i64, ptr ' . $mp . "\n";
        $isRc = $this->ssa->allocReg();
        $out .= '  ' . $isRc . ' = icmp eq i64 ' . $mw . ', ' . (string)\Compile\MemoryAbi::RC_TAG_MAGIC . "\n";
        $out .= '  br i1 ' . $isRc . ', label %' . $oldL . ', label %' . $closL . "\n";
        $out .= $closL . ":\n";
        $iv = new Invoke_($mc->object, $mc->args, Type::cell());
        $out .= $this->emitClosureStructInvoke($iv, $struct, false);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $oldL . ":\n";
        $cvName = '__exinv_recv' . \substr($this->ssa->allocReg(), 2);
        $cvSlot = $this->ssa->allocReg();
        $out .= '  ' . $cvSlot . " = alloca i64\n";
        $out .= '  store i64 ' . $raw . ', ptr ' . $cvSlot . "\n";
        $this->locals->slots[$cvName] = $cvSlot;
        $mc2 = $mc->rebuilt(new \Compile\Mir\LoadLocal($cvName, $mc->object->type), $mc->args, Type::cell());
        $this->inErasedInvokeArm = true;
        $out .= $this->emitNode($mc2);
        $this->inErasedInvokeArm = false;
        $out .= $this->coerceToI64();
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        if ($this->isCellScalarParam($n->type)) {
            $out .= $this->unboxCellToType($n->type);
        }
        if ($n->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }


    /**
     * A callee that is a call's result is +1 under the return convention — a method, a
     * static method, an invoke, or a body this module defines (not a builtin, not by
     * reference) — and nothing else binds it: `call_user_func($this->getRouteResolver())`
     * leaked Laravel's route resolver closure, with the Route it captured, per request.
     * Read right after the callee was emitted ({@see $lastCallWasBuiltin}).
     */
    private function calleeIsOwnedCall(Node $c): bool
    {
        $k = $c->kind;
        if ($k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL || $k === Node::KIND_INVOKE) { return true; }
        if ($k !== Node::KIND_CALL || $this->lastCallWasBuiltin) { return false; }
        $fn = $c->function;
        return isset($this->sigs->paramTypes[$fn]) && !($this->sigs->returnsByRef[$fn] ?? false);
    }

    private function emitErasedInvoke(Invoke_ $n): string
    {
        $shared = $this->erasedInvokeShareable($n);
        $out = $this->emitNode($n->callee);
        // The `[$c, $m]` of `$c::$m()` has no other owner, nor has a conditional's pick
        // (`call_user_func($this->cb ?? $default, …)` retained `$default` and leaked it
        // with everything it captured, per Laravel request). A generator closure holds
        // its own env ({@see EmitLlvmGenerator}), so releasing after the call is safe.
        $calleeFlavor = $n->callee->type->isArray() ? $this->freshRcArgFlavor($n->callee)
            : ($this->condOwnsResult($n->callee) ? $this->condFlavor($n->callee->type)
            : ($n->callee->kind === Node::KIND_CLOSURE ? 'closure'
            : ($n->callee->type->kind === Type::KIND_CELL && $this->calleeIsOwnedCall($n->callee) ? 'cell'
            : (($n->callee->type->kind === Type::KIND_CLOSURE || $n->callee->type->kind === Type::KIND_UNKNOWN)
                && $this->calleeIsOwnedCall($n->callee) ? 'callable' : ''))));
        $out .= $this->coerceToI64();
        $raw = $this->lastValue;
        if ($calleeFlavor === '' && \str_starts_with($raw, '%') && $this->invokeHoldsCallee($n)) {
            $this->rt->needsClosureRc = true;
            $this->rt->needsTagged = true;
            $hp = $this->ssa->allocReg();
            $out .= '  ' . $hp . ' = inttoptr i64 ' . $raw . " to ptr\n  call void @__mir_closure_retain(ptr " . $hp . ")\n";
            $calleeFlavor = 'callable';
        }
        $list = $calleeFlavor !== '' && \str_starts_with($raw, '%') ? $this->ehTmpPush($raw, $calleeFlavor) : '';
        $head = $out . $list;
        $out = '';
        /** @var array<string, string> $owned */
        $owned = [];
        $n = $this->hoistFreshInvokeArgs($n, $out, $owned);
        if ($shared) {
            $out .= $this->emitErasedInvokeShared($n, $raw);
        } else {
            $out .= $this->emitErasedInvokeArms($n, $raw);
        }
        $out .= $this->releaseHoistedArgs($owned);
        $out = $head . ($list === '' ? $out : $this->ehTmpMarkCalls($out) . $this->ehTmpPop(1));
        if ($calleeFlavor !== '' && \str_starts_with($raw, '%')) {
            $resReg = $this->lastValue;
            $resTy = $this->lastValueType;
            $out .= $calleeFlavor === 'callable' ? $this->callableWordDropIr($raw) : $this->rcReleaseReg($raw, $calleeFlavor);
            $this->lastValue = $resReg;
            $this->lastValueType = $resTy;
        }
        return $out;
    }

    /**
     * Can this erased invoke run through {@see erasedInvokeHelper}? Every argument
     * must be a value no by-reference parameter could bind to (a constant, a cast,
     * a call result: nothing the caller would see written back) of a type whose box
     * takes no reference, and there is no spread.
     */
    private function erasedInvokeShareable(Invoke_ $n): bool
    {
        $why = $this->erasedInvokeInlineReason($n);
        if ($why !== '' && \getenv('MANTICORE_ERINV_TRACE') === '1') {
            \fwrite(\STDERR, 'erinv inline: ' . $why . ' @ ' . $this->frame->name . "\n");
        }
        return $why === '';
    }

    /** Why `$n` keeps the inline dispatch, '' when the shared helper can serve it. */
    private function erasedInvokeInlineReason(Invoke_ $n): string
    {
        // `$r = &$f()` binds the address the arms hand back undereferenced.
        if (\getenv('MANTICORE_ERINV_SHARED') === '0') { return 'off'; }
        if ($n->srcArgc === -2) { return 'srcArgc-2'; }
        if ($this->rawRefCall) { return 'ref-bind'; }
        $refGate = $this->closureRefGate(\count($n->args));
        foreach ($n->args as $i => $a) {
            if ($a->kind === Node::KIND_SPREAD) { return 'spread'; }
            if ($this->erinvSlotArg($a)) { continue; }
            // a value at a by-reference slot needs the call site: whether it is one php refuses is known only there
            if (($refGate & (1 << $i)) !== 0 && !$this->isByRefAddressable($a)) { return 'by-ref value'; }
            $k = $a->type->kind;
            // `$this` cannot be reassigned, so no by-reference parameter can write it back.
            $isThis = $a->kind === Node::KIND_LOAD_LOCAL && $a->name === 'this' && $k === Type::KIND_OBJ;
            if (!$isThis && $this->isByRefAddressable($a)) {
                return 'lvalue ' . $a->kind . ':' . $k . ($a->kind === Node::KIND_LOAD_LOCAL ? ' ' . $this->erinvLocalFlags($a->name) : '');
            }
            // An object box takes no reference ({@see boxToCell}); an array box does.
            if ($k !== Type::KIND_CELL && $k !== Type::KIND_UNKNOWN && $k !== Type::KIND_INT && $k !== Type::KIND_BOOL
                && $k !== Type::KIND_FLOAT && $k !== Type::KIND_NULL && $k !== Type::KIND_STRING
                && $k !== Type::KIND_OBJ) { return 'type ' . $k; }
        }
        return '';
    }

    /**
     * A plain CELL local of this frame: the helper takes its slot itself, so an arm
     * binding it by reference writes the caller's variable, as the inline arm does
     * ({@see emitDynByRefArg} hands a cell lvalue's own slot over). A local with
     * reference, alias, capture or global bookkeeping stays with the inline path.
     */
    private function erinvSlotArg(Node $a): bool
    {
        if ($a->kind !== Node::KIND_LOAD_LOCAL || $a->type->kind !== Type::KIND_CELL) { return false; }
        $nm = $a->name;
        $l = $this->locals;
        if (!isset($l->slots[$nm]) && $this->byRefGlobalCellOf($nm) === '') { return false; }
        // The address {@see byRefAddrOf} answers must be that of a CELL: a by-reference
        // parameter of another type, or a box the slot does not say it holds, is not one.
        $rt = $l->refParamTypes[$nm] ?? null;
        if ($rt !== null && $rt->kind !== Type::KIND_CELL) { return false; }
        if ((isset($l->refCellTargets[$nm]) || isset($l->ownedBoxes[$nm])) && !isset($l->refLocals[$nm])) { return false; }
        return !isset($l->captureRefs[$nm]) && !isset($l->byRefCaptured[$nm]) && !isset($l->unsetNames[$nm]) && !isset($l->aliasLocals[$nm])
            && !isset($l->byRefParamWb[$nm]) && !isset($l->elemRefTargets[$nm]) && !isset($l->elemRefBoxes[$nm])
            && !isset($l->aliasBoxNames[$nm]);
    }

    /** For MANTICORE_ERINV_TRACE: the bookkeeping that keeps a local off the slot path. */
    private function erinvLocalFlags(string $nm): string
    {
        $l = $this->locals;
        $f = [];
        if (!isset($l->slots[$nm])) { $f[] = 'noslot'; }
        if (isset($l->refLocals[$nm])) { $f[] = 'refLocals'; }
        if (isset($l->refParamTypes[$nm])) { $f[] = 'refParamTypes'; }
        if (isset($l->captureRefs[$nm])) { $f[] = 'captureRefs'; }
        if (isset($l->globalBacked[$nm])) { $f[] = 'globalBacked'; }
        if (isset($l->byRefCaptured[$nm])) { $f[] = 'byRefCaptured'; }
        if (isset($l->unsetNames[$nm])) { $f[] = 'unsetNames'; }
        if (isset($l->aliasLocals[$nm])) { $f[] = 'aliasLocals'; }
        if (isset($l->refCellTargets[$nm])) { $f[] = 'refCellTargets'; }
        if (isset($l->ownedBoxes[$nm])) { $f[] = 'ownedBoxes'; }
        if (isset($l->byRefParamWb[$nm])) { $f[] = 'byRefParamWb'; }
        if (isset($l->elemRefTargets[$nm])) { $f[] = 'elemRefTargets'; }
        if (isset($l->elemRefBoxes[$nm])) { $f[] = 'elemRefBoxes'; }
        if (isset($l->aliasBoxNames[$nm])) { $f[] = 'aliasBoxNames'; }
        return \implode(',', $f);
    }

    /** The call of the shared helper for `$n`; lastValue as {@see emitErasedInvokeArms} leaves it. */
    private function emitErasedInvokeShared(Invoke_ $n, string $raw): string
    {
        $out = '';
        /** @var string[] $argRegs */
        $argRegs = [];
        $modes = '';
        foreach ($n->args as $a) {
            if ($this->erinvSlotArg($a)) {
                $out .= $this->byRefAddrOf($a);
                $argRegs[] = 'i64 ' . $this->lastValue;
                $modes .= 'r';
                continue;
            }
            $out .= $this->emitNode($a);
            $out .= $this->boxToCell($a->type);
            $argRegs[] = 'i64 ' . $this->lastValue;
            $modes .= 'v';
        }
        $site = $this->siteTraceArgs($n->line, $out);
        $sym = $this->erasedInvokeHelper($modes, $n->srcArgc);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 ' . $sym . '(i64 ' . $raw . ', ' . $site
            . ($argRegs === [] ? '' : ', ' . \implode(', ', $argRegs)) . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        if ($this->isCellScalarParam($n->type)) {
            $out .= $this->unboxCellToType($n->type);
        }
        if ($n->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }

    /**
     * Does the dispatch depend on the calling scope? Only through a compile-time
     * visibility check: callable-array names run without the method table, or an
     * `__invoke` that is not public.
     */
    private function erinvScopeMatters(): bool
    {
        if ($this->erinvScopeMemo !== null) { return $this->erinvScopeMemo; }
        $matters = $this->callableArrayMethods !== [] && !$this->dynamicMethodMeta;
        if (!$matters) {
            foreach ($this->classes as $cd) {
                $mm = $cd->methodMeta['__invoke'] ?? null;
                if ($mm !== null && $mm->visibility !== 'public') { $matters = true; break; }
            }
        }
        $this->erinvScopeMemo = $matters;
        return $matters;
    }

    private ?bool $erinvScopeMemo = null;

    /**
     * `i64 line, ptr file` of this call site, for a shared helper that pushes the
     * trace frames of the calls it makes: the frame's line and file, the site the
     * enclosing helper was handed, or none inside a helper that has no site.
     */
    private function siteTraceArgs(int $line, string &$out): string
    {
        // The file always goes over: a Throwable built in the helper stores it.
        if ($this->btLineOverride !== '' && $this->ssa === $this->btLineOverrideSsa) {
            return 'i64 ' . $this->btLineOverride . ', ptr ' . $this->btFileOverride;
        }
        if ($this->cellSinkFnOverride !== null) {
            return 'i64 0, ptr ' . $this->strLitId($this->pool->intern("\0"));
        }
        $file = 'ptr ' . $this->strLitId($this->pool->intern($this->frameFile()));
        if (!$this->rt->needsBacktrace) { return 'i64 ' . (string)$line . ', ' . $file; }
        $fn = $this->frame->name;
        if ($fn === '') { return 'i64 ' . (string)$line . ', ' . $file; }
        if (!isset($this->btBaseLine[$fn])) {
            $this->btBaseLine[$fn] = $line;
            $this->litTableBodies .= '@.btl.' . $this->mangle($fn) . ' = linkonce_odr constant i64 ' . (string)$line . "\n";
        }
        $b = $this->ssa->allocReg();
        $out .= '  ' . $b . ' = load i64, ptr @.btl.' . $this->mangle($fn) . "\n";
        $abs = $this->ssa->allocReg();
        $out .= '  ' . $abs . ' = add i64 ' . $b . ', ' . (string)($line - $this->btBaseLine[$fn]) . "\n";
        return 'i64 ' . $abs . ', ' . $file;
    }

    /** Make the body being built take its call site as `%btline` / `%btfile` ({@see siteTraceArgs}). */
    private function useSiteTraceParams(): void
    {
        $this->btLineOverride = '%btline';
        $this->btFileOverride = '%btfile';
        $this->btLineOverrideSsa = $this->ssa;
    }

    private string $btFileOverride = '';

    /** Call-site line for {@see btPush} inside {@see erasedInvokeHelper}: a register, '' elsewhere.
     *  Only for that helper's own body, not for a helper built while it emits. */
    private string $btLineOverride = '';
    private ?SsaBuilder $btLineOverrideSsa = null;

    /** @var array<string, string> argc|srcArgc|scope|trace => helper symbol */
    private array $erinvSyms = [];

    /**
     * `i64 (i64 callee, i64 line, i64 arg...)`: the whole erased-invoke dispatch
     * (function names, callable arrays, `__invoke`, closures) for `$argc` cell
     * arguments, once per module instead of once per site: on symfony-demo 945 sites
     * carried 388 MB of it, about 15% of the module.
     */
    private function erasedInvokeHelper(string $modes, int $srcArgc): string
    {
        $argc = \strlen($modes);
        $scope = $this->erinvScopeMatters() ? ($this->accessScope() ?? '?') : '';
        $key = $modes . '|' . (string)$srcArgc . '|' . $scope . '|' . ($this->rt->needsBacktrace ? 't' : '');
        if (isset($this->erinvSyms[$key])) { return $this->erinvSyms[$key]; }
        $sym = '@' . $this->mirHelperSym($this->keyedHelperName('__mir_erinv_', $key));
        $this->erinvSyms[$key] = $sym;

        $oldSsa = $this->ssa;
        $oldLocals = $this->locals;
        $oldCf = $this->cf;
        $oldArena = $this->arena;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $oldClassId = $this->classIdReg;
        $oldRawRef = $this->rawRefCall;
        $oldSpread = $this->spreadTail;
        $oldPad = $this->lastPadArgs;
        $oldVdResult = $this->vdResult;
        $oldVdArm = $this->vdArmList;
        $oldVdArgc = $this->vdSiteArgc;
        $oldCellSinkOrd = $this->cellSinkOrd;
        $oldCellSinkFn = $this->cellSinkFnOverride;
        $oldCellProv = $this->cellProv;
        $oldBtLine = $this->btLineOverride;
        $oldBtFile = $this->btFileOverride;
        $oldBtSsa = $this->btLineOverrideSsa;
        $oldPrelude = $this->frame->isPrelude;

        $this->ssa = new SsaBuilder();
        $this->btLineOverrideSsa = $this->ssa;
        // A `hidden` module helper, not the linkonce_odr prelude body of the site that
        // happened to ask first: a prelude frame kept the variadic pack and default pad
        // arms out of EVERY site's copy, and symfony's listener closure (`...$args`)
        // took the event object as its pack.
        $this->frame->isPrelude = false;
        $this->ssa->reset();
        $this->resetCellGuardFrame();
        $this->cellSinkFnOverride = \ltrim($sym, '@');
        $this->locals = new LocalSlots();
        $this->cf = new ControlFlow();
        $this->arena = new ArenaContext();
        $this->rawRefCall = false;
        $this->spreadTail = null;
        $this->lastPadArgs = '';
        $this->vdResult = '';
        $this->vdArmList = '';
        $this->vdSiteArgc = 0;
        $this->useSiteTraceParams();

        $params = 'i64 %callee, i64 %btline, ptr %btfile';
        $body = '';
        /** @var Node[] $args */
        $args = [];
        for ($i = 0; $i < $argc; $i = $i + 1) {
            $name = '__mc_erinv_a' . (string)$i;
            if ($modes[$i] === 'r') {
                // The caller's variable by reference, as a `&$x` parameter receives it:
                // a by-value arm reads through it, a by-reference one binds it.
                $params .= ', i64 %a' . (string)$i;
                $slot = $this->ssa->allocReg();
                $body .= '  ' . $slot . " = alloca i64\n  store i64 %a" . (string)$i . ', ptr ' . $slot . "\n";
                $this->locals->slots[$name] = $slot;
                $this->locals->refLocals[$name] = true;
                $this->locals->refParamTypes[$name] = Type::cell();
                $args[] = new \Compile\Mir\LoadLocal($name, Type::cell());
                continue;
            }
            $params .= ', i64 %a' . (string)$i;
            $slot = $this->ssa->allocReg();
            $body .= '  ' . $slot . " = alloca i64\n  store i64 %a" . (string)$i . ', ptr ' . $slot . "\n";
            $this->locals->slots[$name] = $slot;
            $args[] = new \Compile\Mir\LoadLocal($name, Type::cell());
        }
        $cslot = $this->ssa->allocReg();
        $body .= '  ' . $cslot . " = alloca i64\n  store i64 %callee, ptr " . $cslot . "\n";
        $this->locals->slots['__mc_erinv_callee'] = $cslot;
        $inv = new Invoke_(new \Compile\Mir\LoadLocal('__mc_erinv_callee', Type::cell()), $args, Type::cell());
        $inv->srcArgc = $srcArgc;
        $body .= $this->emitErasedInvokeArms($inv, '%callee');
        $text = 'define hidden i64 ' . $sym . '(' . $params . ") {\nentry:\n" . $body
            . '  ret i64 ' . $this->lastValue . "\n}\n\n";
        if ($this->irIsClosed($text)) {
            $this->dynamicMethodHelpers['erinv|' . $key] = $text;
        } else {
            throw new \RuntimeException('EmitLlvm: erased-invoke helper ' . $sym . ' does not close');
        }

        $this->frame->isPrelude = $oldPrelude;
        $this->btLineOverride = $oldBtLine;
        $this->btFileOverride = $oldBtFile;
        $this->btLineOverrideSsa = $oldBtSsa;
        $this->ssa = $oldSsa;
        $this->locals = $oldLocals;
        $this->cf = $oldCf;
        $this->arena = $oldArena;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        $this->classIdReg = $oldClassId;
        $this->rawRefCall = $oldRawRef;
        $this->spreadTail = $oldSpread;
        $this->lastPadArgs = $oldPad;
        $this->vdResult = $oldVdResult;
        $this->vdArmList = $oldVdArm;
        $this->vdSiteArgc = $oldVdArgc;
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        return $sym;
    }

    /**
     * Drop a `callable` word whose representation is only known at run time: a
     * tagged cell, a raw closure env, a raw callable array or a raw object. A raw
     * pointer is tagged by its allocator header (array magic at -8 → array cell,
     * anything else → object cell, whose drop tells an object from a closure env)
     * and dropped as that cell. `call_user_func($this->getRouteResolver())` with
     * `@return \Closure` leaked Laravel's route resolver and its Route per request.
     */
    private function callableWordDropIr(string $w): string
    {
        $this->rt->needsTagged = true;
        $tagL = $this->ssa->allocLabel('cwd.tag');
        $rawL = $this->ssa->allocLabel('cwd.raw');
        $ptrL = $this->ssa->allocLabel('cwd.ptr');
        $endL = $this->ssa->allocLabel('cwd.end');
        $istag = $this->ssa->allocReg();
        $out = '  ' . $istag . ' = icmp ugt i64 ' . $w . ', ' . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n";
        $out .= '  br i1 ' . $istag . ', label %' . $tagL . ', label %' . $rawL . "\n";
        $out .= $tagL . ":\n  call void @__mir_cell_drop(i64 " . $w . ")\n  br label %" . $endL . "\n";
        $big = $this->ssa->allocReg();
        $out .= $rawL . ":\n  " . $big . ' = icmp ugt i64 ' . $w . ', ' . (string)\Compile\MemoryAbi::CELL_OBJ_MIN_PAYLOAD . "\n";
        $out .= '  br i1 ' . $big . ', label %' . $ptrL . ', label %' . $endL . "\n";
        $p = $this->ssa->allocReg();
        $hp = $this->ssa->allocReg();
        $h = $this->ssa->allocReg();
        $hm = $this->ssa->allocReg();
        $isArr = $this->ssa->allocReg();
        $tag = $this->ssa->allocReg();
        $cell = $this->ssa->allocReg();
        $out .= $ptrL . ":\n  " . $p . ' = inttoptr i64 ' . $w . " to ptr\n";
        $out .= '  ' . $hp . ' = getelementptr inbounds i8, ptr ' . $p . ", i64 -8\n";
        $out .= '  ' . $h . ' = load i64, ptr ' . $hp . "\n";
        // Array buffers carry RC_TAG_MAGIC + 1..3 at -8 (vec / hashed / arena), an object + 0.
        $out .= '  ' . $hm . ' = sub i64 ' . $h . ', ' . (string)(\Compile\MemoryAbi::RC_TAG_MAGIC + 1) . "\n";
        $out .= '  ' . $isArr . ' = icmp ult i64 ' . $hm . ", 3\n";
        $out .= '  ' . $tag . ' = select i1 ' . $isArr . ', i64 ' . (string)\Compile\MemoryAbi::CELL_ARRAY_TAG_BITS
              . ', i64 ' . (string)\Compile\MemoryAbi::CELL_OBJ . "\n";
        $out .= '  ' . $cell . ' = or i64 ' . $w . ', ' . $tag . "\n";
        $out .= '  call void @__mir_cell_drop(i64 ' . $cell . ")\n  br label %" . $endL . "\n";
        return $out . $endL . ":\n";
    }

    /**
     * Evaluate every argument that RUNS CODE (a call, an invoke, a `new`, a
     * concat, an array literal) once, after the callee, into a slot, and answer
     * the invoke over LoadLocals of those slots. Each dispatch arm below (by-name
     * function arms, the callable-array arms, `__invoke`, the closure struct)
     * re-emits the argument nodes, so an argument that is itself a dynamic call
     * was spliced once per arm, recursively: symfony's NullAdapter::get
     * (`$callback((self::$createCacheItem)($key), $save)`) emitted 68 copies of
     * the inner dispatch, 5.7 MB of IR for one line. A plain variable, property
     * or element read stays in place — it may be the by-reference target of the
     * arm that runs. Fresh +1 arguments land in `$owned` for
     * {@see releaseHoistedArgs}, as {@see dynHoistOperand} does for `$o->$m()`.
     *
     * @param array<string, string> $owned
     */
    private function hoistFreshInvokeArgs(Invoke_ $n, string &$out, array &$owned): Invoke_
    {
        $need = false;
        // a value at a by-reference slot stays where it is: hoisted, it would be a variable php refuses nothing for
        $refGate = $this->closureRefGate(\count($n->args));
        foreach ($n->args as $i => $a) {
            $o = $a->kind === Node::KIND_SPREAD ? $this->asSpreadNode($a)->operand : $a;
            if ($this->invokeArgRunsCode($o) && ($refGate & (1 << $i)) === 0) { $need = true; }
        }
        if (!$need) { return $n; }
        $args = [];
        foreach ($n->args as $i => $a) {
            if ($a->kind === Node::KIND_SPREAD) {
                $sp = $this->asSpreadNode($a);
                $args[] = $this->invokeArgRunsCode($sp->operand)
                    ? new \Compile\Mir\Spread_($this->dynHoistOperand($sp->operand, $out, $owned, false), $a->type)
                    : $a;
            } else {
                $args[] = $this->invokeArgRunsCode($a) && ($refGate & (1 << $i)) === 0 ? $this->dynHoistOperand($a, $out, $owned, true) : $a;
            }
        }
        $n2 = new Invoke_($n->callee, $args, $n->type);
        $n2->line = $n->line;
        $n2->byValue = $n->byValue;
        return $n2;
    }

    private function invokeArgRunsCode(Node $o): bool
    {
        $k = $o->kind;
        return $k === Node::KIND_CALL || $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL
            || $k === Node::KIND_INVOKE || $k === Node::KIND_CONCAT || $k === Node::KIND_NEW_OBJ
            || $k === Node::KIND_ARRAY_LIT;
    }

    /** @param array<string, string> $owned */
    private function releaseHoistedArgs(array $owned): string
    {
        if ($owned === []) { return ''; }
        $resReg = $this->lastValue;
        $resTy = $this->lastValueType;
        $out = '';
        foreach ($owned as $slot => $flavor) {
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = load i64, ptr ' . $slot . "\n";
            $out .= $this->rcReleaseReg($v, $flavor);
        }
        $this->lastValue = $resReg;
        $this->lastValueType = $resTy;
        return $out;
    }

    private function emitErasedInvokeArms(Invoke_ $n, string $raw): string
    {
        $out = '';
        $out .= $this->cellTagIr($raw);
        $tag0 = $this->cellTagReg;
        // A RAW word is classified by its allocator header, as if it were
        // boxed: array magic at -8 → tag 7, object/enum magic → tag 8. A
        // `callable` slot holds a callable ARRAY raw ({@see emitInvoke}), and a
        // raw word otherwise read as a double went to the closure arm.
        $tslot = $this->ssa->allocReg();
        $out .= '  ' . $tslot . " = alloca i64\n";
        $out .= '  store i64 ' . $tag0 . ', ptr ' . $tslot . "\n";
        // …and so is the payload of an OBJECT-tagged box: a callable array
        // stored through a `callable` slot into an erased buffer reads back
        // boxed by the buffer's object hint.
        $rb = $this->ssa->allocReg();
        $out .= '  ' . $rb . ' = icmp ugt i64 ' . $raw . ", -4503599627370496\n";
        $is8 = $this->ssa->allocReg();
        $out .= '  ' . $is8 . ' = icmp eq i64 ' . $tag0 . ", 8\n";
        $nb = $this->ssa->allocReg();
        $out .= '  ' . $nb . ' = xor i1 ' . $rb . ", true\n";
        $probe = $this->ssa->allocReg();
        $out .= '  ' . $probe . ' = or i1 ' . $nb . ', ' . $is8 . "\n";
        $pw = $this->ssa->allocReg();
        $out .= '  ' . $pw . ' = and i64 ' . $raw . ", 281474976710655\n";
        $rawL = $this->ssa->allocLabel('erinv.raw');
        $rchkL = $this->ssa->allocLabel('erinv.rawchk');
        $tdoneL = $this->ssa->allocLabel('erinv.tag');
        $out .= '  br i1 ' . $probe . ', label %' . $rawL . ', label %' . $tdoneL . "\n";
        $out .= $rawL . ":\n";
        $out .= $this->plausiblePtrIr($pw);
        $out .= '  br i1 ' . $this->plausiblePtrReg . ', label %' . $rchkL . ', label %' . $tdoneL . "\n";
        $out .= $rchkL . ":\n";
        $rp8 = $this->ssa->allocReg();
        $out .= '  ' . $rp8 . ' = inttoptr i64 ' . $pw . " to ptr\n";
        $rg8 = $this->ssa->allocReg();
        $out .= '  ' . $rg8 . ' = getelementptr inbounds i8, ptr ' . $rp8 . ", i64 -8\n";
        $rw8 = $this->ssa->allocReg();
        $out .= '  ' . $rw8 . ' = load i64, ptr ' . $rg8 . "\n";
        $isArrM = $this->magicMatchIr($rw8, [\Compile\MemoryAbi::ARRAY_TAG_MAGIC,
            \Compile\MemoryAbi::ARRAY_TAG_ARENA, \Compile\MemoryAbi::ASSOC_TAG_MAGIC]);
        $out .= $this->magicMatchOut;
        $isObjM = $this->magicMatchIr($rw8, [\Compile\MemoryAbi::RC_TAG_MAGIC, \Compile\MemoryAbi::ENUM_TAG_MAGIC]);
        $out .= $this->magicMatchOut;
        $t8 = $this->ssa->allocReg();
        $out .= '  ' . $t8 . ' = select i1 ' . $isObjM . ', i64 8, i64 ' . $tag0 . "\n";
        $t7 = $this->ssa->allocReg();
        $out .= '  ' . $t7 . ' = select i1 ' . $isArrM . ', i64 7, i64 ' . $t8 . "\n";
        $out .= '  store i64 ' . $t7 . ', ptr ' . $tslot . "\n";
        $out .= '  br label %' . $tdoneL . "\n";
        $out .= $tdoneL . ":\n";
        $tag = $this->ssa->allocReg();
        $out .= '  ' . $tag . ' = load i64, ptr ' . $tslot . "\n";
        $isStr = $this->ssa->allocReg();
        $out .= '  ' . $isStr . ' = icmp eq i64 ' . $tag . ", 4\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $nameL = $this->ssa->allocLabel('erinv.name');
        $closL = $this->ssa->allocLabel('erinv.clos');
        $endL = $this->ssa->allocLabel('erinv.end');
        $out .= '  br i1 ' . $isStr . ', label %' . $nameL . ', label %' . $closL . "\n";

        $out .= $nameL . ":\n";
        $keyM = $this->ssa->allocReg();
        $out .= '  ' . $keyM . ' = and i64 ' . $raw . ", 281474976710655\n";
        $keyP = $this->ssa->allocReg();
        $out .= '  ' . $keyP . ' = inttoptr i64 ' . $keyM . " to ptr\n";
        $out .= $this->emitDynFnCall($n, $keyP);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";

        $out .= $closL . ":\n";
        $stM = $this->ssa->allocReg();
        $out .= '  ' . $stM . ' = and i64 ' . $raw . ", 281474976710655\n";
        $struct = $this->ssa->allocReg();
        $out .= '  ' . $struct . ' = inttoptr i64 ' . $stM . " to ptr\n";
        // An INVOKABLE OBJECT in the slot (a class with __invoke — symfony's
        // AllowedValueSubset handed through `mixed`) is not a closure struct:
        // its slot 0 is a class descriptor, and calling through it as a code
        // pointer crashed. An object carries RC_TAG_MAGIC at ptr-8 (a closure
        // env does not), so it takes `->__invoke(...)` by runtime class. The
        // callee is re-read for that call, so only a pure one qualifies.
        $ck0 = $n->callee->kind;
        // A CALLABLE ARRAY (`[$obj, 'method']`, tag 7) is no closure env either:
        // calling through its header jumped to the array's length word (symfony
        // EventDispatcher::callListeners over `[$progressOutput, 'on…']`). It is
        // `$c[0]->{$c[1]}(...)`, and the only names `$c[1]` can hold are the ones
        // a `[$x, 'name']` literal spells ({@see Module::$callableArrayMethods}):
        // one strcmp arm each, an erased-receiver method call by runtime class.
        // The callee is re-read per arm, so only a pure one qualifies.
        $staticCallable = isset($this->sigs->paramTypes['__mc_static_callable']);
        if (($this->callableArrayMethods !== [] || $this->callableArrayAnyName || $staticCallable) && $n->srcArgc !== -2) {
            $isArrT = $this->ssa->allocReg();
            $out .= '  ' . $isArrT . ' = icmp eq i64 ' . $tag . ", 7\n";
            $arrL = $this->ssa->allocLabel('erinv.arr');
            $noArrL = $this->ssa->allocLabel('erinv.notarr');
            $out .= '  br i1 ' . $isArrT . ', label %' . $arrL . ', label %' . $noArrL . "\n";
            $out .= $arrL . ":\n";
            // The classified ARRAY, as a proper array cell in a scratch local —
            // the callee's own word may be raw or object-tagged.
            $avName = '__erinv_arr' . \substr($this->ssa->allocReg(), 2);
            $avSlot = $this->ssa->allocReg();
            $out .= '  ' . $avSlot . " = alloca i64\n";
            $avW = $this->ssa->allocReg();
            $out .= '  ' . $avW . ' = or i64 ' . $pw . ", -2533274790395904\n";
            $out .= '  store i64 ' . $avW . ', ptr ' . $avSlot . "\n";
            $this->locals->slots[$avName] = $avSlot;
            $out .= '  store i64 ' . (string)\Compile\MemoryAbi::CELL_NULL . ', ptr ' . $res . "\n";
            if ($staticCallable) {
                $out .= $this->emitStaticCallableArm($n, $avName, $res, $endL);
            }
            if ($this->callableArrayMethods !== [] || $this->callableArrayAnyName) {
                $out .= $this->emitInstanceCallableArm($n, $avName, $res, $endL);
            }
            $out .= '  br label %' . $endL . "\n";
            $out .= $noArrL . ":\n";
        }
        $calleeNode = $n->callee;
        $pureCallee = $ck0 === Node::KIND_LOAD_LOCAL || $ck0 === Node::KIND_PROPERTY_ACCESS;
        if (!$pureCallee && $n->srcArgc !== -2 && $this->anyClassHasMethod('__invoke')) {
            // An impure callee (`id($o)(3)`) was evaluated once into $raw: hand the
            // `__invoke` call a scratch local over that word instead of re-running it.
            $cvName = '__erinv_obj' . \substr($this->ssa->allocReg(), 2);
            $cvSlot = $this->ssa->allocReg();
            $out .= '  ' . $cvSlot . " = alloca i64\n";
            $out .= '  store i64 ' . $raw . ', ptr ' . $cvSlot . "\n";
            $this->locals->slots[$cvName] = $cvSlot;
            $calleeNode = new \Compile\Mir\LoadLocal($cvName, Type::cell());
            $pureCallee = true;
        }
        if ($pureCallee
            && $n->srcArgc !== -2
            && $this->anyClassHasMethod('__invoke')) {
            $isObjT = $this->ssa->allocReg();
            $out .= '  ' . $isObjT . ' = icmp eq i64 ' . $tag . ", 8\n";
            $objL = $this->ssa->allocLabel('erinv.obj');
            $chkL = $this->ssa->allocLabel('erinv.objchk');
            $cloL = $this->ssa->allocLabel('erinv.closure');
            $out .= '  br i1 ' . $isObjT . ', label %' . $chkL . ', label %' . $cloL . "\n";
            $out .= $chkL . ":\n";
            $mp = $this->ssa->allocReg();
            $out .= '  ' . $mp . ' = getelementptr inbounds i8, ptr ' . $struct . ", i64 -8\n";
            $mw = $this->ssa->allocReg();
            $out .= '  ' . $mw . ' = load i64, ptr ' . $mp . "\n";
            $isRc = $this->ssa->allocReg();
            $out .= '  ' . $isRc . ' = icmp eq i64 ' . $mw . ', ' . (string)\Compile\MemoryAbi::RC_TAG_MAGIC . "\n";
            $out .= '  br i1 ' . $isRc . ', label %' . $objL . ', label %' . $cloL . "\n";
            $out .= $objL . ":\n";
            $mc = new \Compile\Mir\MethodCall_($calleeNode, '__invoke', $n->args, Type::cell());
            $mc->srcArgc = \count($n->args);
            $this->inErasedInvokeArm = true;
            $out .= $this->emitNode($mc);
            $this->inErasedInvokeArm = false;
            $out .= $this->coerceToI64();
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $cloL . ":\n";
        }
        // No boxing here: the uniform closure ABI ALREADY returns a scalar as a
        // tagged cell, so re-boxing turned a string cell into an int cell whose
        // payload was then dereferenced as a char* (segfault). The join unboxes
        // once, exactly as the direct closure path does.
        $out .= $this->emitClosureStructInvoke($n, $struct, false);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";

        $out .= $endL . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        if ($this->isCellScalarParam($n->type)) {
            $out .= $this->unboxCellToType($n->type);
        }
        if ($n->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }

    /**
     * `[$obj, 'm'](...)` — `$c[0]->{$c[1]}(...)` by runtime class, the names
     * limited to the ones a `[$x, 'name']` literal spells. Branches to `$endL`
     * with the result in `$res`, or falls through when `$c[1]` names none.
     */
    private function emitInstanceCallableArm(Invoke_ $n, string $avName, string $res, string $endL): string
    {
        $out = '';
        $mname = new \Compile\Mir\ArrayAccess_(new \Compile\Mir\LoadLocal($avName, Type::cell()),
            new \Compile\Mir\IntConst(1, Type::int_()), Type::cell());
        $out .= $this->emitNode($mname);
        $out .= $this->coerceToI64();
        $mw = $this->lastValue;
        $out .= $this->cellTagIr($mw);
        $isS = $this->ssa->allocReg();
        $out .= '  ' . $isS . ' = icmp eq i64 ' . $this->cellTagReg . ", 4\n";
        $sL = $this->ssa->allocLabel('erinv.arrname');
        $out .= '  br i1 ' . $isS . ', label %' . $sL . ', label %' . $endL . "\n";
        $out .= $sL . ":\n";
        // `$c[0]->{$c[1]}(...)` through the method table when the module has
        // one: a name chain here spliced one arm per `[$x, 'name']` literal of
        // the program into every erased invoke (62 645 strcmp arms, +128 MB
        // of IR, in php-cs-fixer).
        $viaTable = null;
        if ($this->dynamicMethodMeta) {
            $dpc = new \Compile\Mir\DynProp_(
                new \Compile\Mir\ArrayAccess_(new \Compile\Mir\LoadLocal($avName, Type::cell()),
                    new \Compile\Mir\IntConst(0, Type::int_()), Type::cell()),
                new \Compile\Mir\ArrayAccess_(new \Compile\Mir\LoadLocal($avName, Type::cell()),
                    new \Compile\Mir\IntConst(1, Type::int_()), Type::cell()),
                Type::cell());
            $dpc->scope = \Compile\Mir\DynProp_::ANY_SCOPE;
            $ivc = new \Compile\Mir\Invoke_($dpc, $n->args, Type::cell());
            /** @var array<string, Type> $cams */
            $cams = [];
            foreach ($this->callableArrayMethods as $cm => $_) { $cams[(string)$cm] = Type::cell(); }
            $viaTable = $this->emitDynMethodDispatch($dpc, $ivc, $cams);
        }
        if ($viaTable !== null) {
            $out .= $viaTable;
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        } else {
            $mm = $this->ssa->allocReg();
            $out .= '  ' . $mm . ' = and i64 ' . $mw . ", 281474976710655\n";
            $mp = $this->ssa->allocReg();
            $out .= '  ' . $mp . ' = inttoptr i64 ' . $mm . " to ptr\n";
            $this->rt->needsStrcmp = true;
            foreach ($this->callableArrayMethods as $cm => $_) {
                $hitL = $this->ssa->allocLabel('erinv.arrhit');
                $nextL = $this->ssa->allocLabel('erinv.arrnext');
                $cr = $this->ssa->allocReg();
                $out .= '  ' . $cr . ' = call i32 @strcmp(ptr ' . $mp . ', ptr ' . $this->litStr((string)$cm) . ")\n";
                $ce = $this->ssa->allocReg();
                $out .= '  ' . $ce . ' = icmp eq i32 ' . $cr . ", 0\n";
                $out .= '  br i1 ' . $ce . ', label %' . $hitL . ', label %' . $nextL . "\n";
                $out .= $hitL . ":\n";
                $recv = new \Compile\Mir\ArrayAccess_(new \Compile\Mir\LoadLocal($avName, Type::cell()),
                    new \Compile\Mir\IntConst(0, Type::int_()), Type::cell());
                $out .= $this->emitNode(new \Compile\Mir\MethodCall_($recv, (string)$cm, $n->args, Type::cell()));
                $out .= $this->coerceToI64();
                $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
                $out .= '  br label %' . $endL . "\n";
                $out .= $nextL . ":\n";
            }
        }
        return $out;
    }

    /**
     * `['C', 'm'](...)` — `$c[0]` a class-NAME string: the static method runs
     * through the synthesized `__mc_static_callable`
     * ({@see TrampolineSynth::staticCallableSource}), the arguments packed as a
     * cell array. Branches to `$endL` with the result in `$res`, or falls through
     * when `$c[0]` / `$c[1]` is not a string. '' for an argument list that is
     * neither plain values nor one spread array.
     */
    private function emitStaticCallableArm(Invoke_ $n, string $avName, string $res, string $endL): string
    {
        $spread = null;
        foreach ($n->args as $a) {
            if ($a->kind !== Node::KIND_SPREAD) { continue; }
            if (\count($n->args) !== 1) { return ''; }
            $spread = $this->asSpreadNode($a)->operand;
            $sk = $spread->type->kind;
            if (!$spread->type->isArray() && $sk !== Type::KIND_CELL && $sk !== Type::KIND_UNKNOWN) { return ''; }
        }
        $out = '';
        $words = [];
        foreach ([0, 1] as $i) {
            $out .= $this->emitNode(new \Compile\Mir\ArrayAccess_(new \Compile\Mir\LoadLocal($avName, Type::cell()),
                new \Compile\Mir\IntConst($i, Type::int_()), Type::cell()));
            $out .= $this->coerceToI64();
            $words[] = $this->lastValue;
        }
        $stL = $this->ssa->allocLabel('erinv.static');
        $notL = $this->ssa->allocLabel('erinv.notstatic');
        $out .= $this->cellTagIr($words[0]);
        $s0 = $this->ssa->allocReg();
        $out .= '  ' . $s0 . ' = icmp eq i64 ' . $this->cellTagReg . ", 4\n";
        $out .= $this->cellTagIr($words[1]);
        $s1 = $this->ssa->allocReg();
        $out .= '  ' . $s1 . ' = icmp eq i64 ' . $this->cellTagReg . ", 4\n";
        $both = $this->ssa->allocReg();
        $out .= '  ' . $both . ' = and i1 ' . $s0 . ', ' . $s1 . "\n";
        $out .= '  br i1 ' . $both . ', label %' . $stL . ', label %' . $notL . "\n";
        $out .= $stL . ":\n";
        $fresh = true;
        if ($spread === null) {
            $elems = [];
            foreach ($n->args as $a) { $elems[] = new \Compile\Mir\ArrayElement_(null, $a); }
            $out .= $this->emitNode(new \Compile\Mir\ArrayLit($elems, Type::vec(Type::cell())));
            $out .= $this->coerceToPtr();
        } elseif (!$spread->type->isArray()) {
            // An erased pack (`$args = $this->resolve(...)`): only an ARRAY cell
            // unpacks here; anything else keeps the paths below.
            $out .= $this->emitNode($spread);
            $out .= $this->coerceToI64();
            $pw = $this->lastValue;
            $out .= $this->cellTagIr($pw);
            $isA = $this->ssa->allocReg();
            $out .= '  ' . $isA . ' = icmp eq i64 ' . $this->cellTagReg . ", 7\n";
            $packL = $this->ssa->allocLabel('erinv.staticpack');
            $out .= '  br i1 ' . $isA . ', label %' . $packL . ', label %' . $notL . "\n";
            $out .= $packL . ":\n";
            $this->lastValue = $pw;
            $this->lastValueType = 'i64';
            $fresh = false;
            $out .= $this->cellToPtr();
        } else {
            $el = $spread->type->element;
            $out .= $this->emitNode($spread);
            if ($el !== null && $el->kind !== Type::KIND_CELL && $el->kind !== Type::KIND_UNKNOWN) {
                $out .= $this->coerceToPtr();
                $out .= $this->emitVecToCellArray($el);
            } else {
                $fresh = false;
            }
            $out .= $this->cellToPtr();
        }
        $argsI = $this->ssa->allocReg();
        $out .= '  ' . $argsI . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
        $cI = $this->ssa->allocReg();
        $out .= '  ' . $cI . ' = and i64 ' . $words[0] . ", 281474976710655\n";
        $mI = $this->ssa->allocReg();
        $out .= '  ' . $mI . ' = and i64 ' . $words[1] . ", 281474976710655\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @manticore___mc_static_callable(i64 ' . $cI . ', i64 ' . $mI . ', i64 ' . $argsI . ")\n";
        $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
        if ($fresh) { $out .= $this->rcReleaseReg($argsI, 'veccell'); }
        $out .= '  br label %' . $endL . "\n";
        $out .= $notL . ":\n";
        return $out;
    }

    /**
     * The closure-struct call itself, given the already-materialized env `ptr`.
     * Split out of {@see emitInvoke} so an erased callee can reach it with a
     * payload masked out of a NaN-boxed cell. `$unboxResult` is false when the
     * caller merges arms and unboxes once at the join.
     */
    private function emitClosureStructInvoke(Invoke_ $n, string $struct, bool $unboxResult = true): string
    {
        $iv = $n;
        $out = '';
        $fn = $iv->callee->type->class ?? '';
        $argList = 'ptr ' . $struct;
        $argTypes = 'ptr';
        // Uniform closure ABI: box each scalar arg into a tagged cell so the
        // call works whether the callee is known or a dynamic `callable` (the
        // closure entry unboxes a concrete-scalar param). Without this a
        // cell-typed param reads the raw arg bits → a string renders as its
        // pointer.
        //
        // A typed ARRAY arg is CELLIFIED (its values boxed) ONLY when the
        // callee param is ERASED (cell/unknown) — the same boundary rule the
        // scalar box/unbox already follows. A typed `assoc[string,int]` handed
        // to an untyped `$p` reads back RAW via `$p["k"]` (the read types cell
        // but the storage is raw), so the callee misboxes it. Gating on the
        // param type — not the arg type — is the fix: a callee whose param is a
        // TYPED array (an array_map-style callback) still gets the raw array it
        // expects, so cellifying blindly (which crashed self-host) is avoided.
        $known = $fn !== '' && isset($this->closureCaptures[$fn]);
        // A closure's params are PREFIXED by its captures (EmitLlvmModule emits
        // `ptr %env` plus params[capCnt..]), and every sig mask — paramTypes,
        // refParams — is index-parallel to that FULL list. The argument at
        // position $pi is therefore params[$capCnt + $pi]; indexing from 0 read
        // a CAPTURE's type instead, so every boxing decision below was made
        // against the wrong param for any closure that captures anything.
        $capCnt = $known ? ($this->closureCaptures[$fn] ?? 0) : 0;
        $calleeParams = $known ? ($this->sigs->paramTypes[$fn] ?? []) : [];
        $calleeRefs = $known ? ($this->sigs->refParams[$fn] ?? []) : [];
        // ── the DYNAMIC by-ref mask ──
        // A `\Closure`-typed callee has no static mask, so until now every
        // argument crossed by value — while the callee, which knows its own
        // params, unconditionally DEREFERENCES a by-ref one. symfony/cache's
        // `(self::$mergeByLifetime)(…, $expiredIds, …)` is exactly that shape.
        // The mask cannot ride in the closure value (its negative header is
        // fully spoken for by the env lifetime words, and a CAPTURELESS closure
        // has no header at all), so recover it from what the struct does carry:
        // the fn ptr in slot 0, compared against the module's own closures.
        // `closureRefUnion` gates the whole thing — it is 0 for any program
        // without a by-ref closure param, and then nothing below is emitted.
        $dynMask = '';
        $dynFp = '';
        $refGate = 0;
        $dynRawMask = '';
        $dynReboxSlots = [];
        $dynReboxTmps = [];
        $dynReboxBits = [];
        $dynReboxUnbox = [];
        /** @var string[] $invReboxSlots */
        $invReboxSlots = [];
        /** @var string[] $invReboxTmps */
        $invReboxTmps = [];
        /** @var string[] $invBoxSlots */
        $invBoxSlots = [];
        /** @var string[] $invBoxTmps */
        $invBoxTmps = [];
        /** @var Type[] $invBoxTypes */
        $invBoxTypes = [];
        if (!$known) {
            $refGate = $this->closureRefGate(\count($iv->args));
            if ($refGate !== 0) {
                $dynFp = $this->ssa->allocReg();
                $out .= '  ' . $dynFp . ' = load i64, ptr ' . $struct . "\n";
                $out .= $this->closureRefMaskChain($dynFp);
                $dynMask = $this->lastValue;
                if (($this->closureRawRefUnion() & $refGate) !== 0) {
                    $out .= $this->closureRefMaskChain($dynFp, true);
                    $dynRawMask = $this->lastValue;
                }
            }
        }
        // A `...$arr` spread into a DYNAMIC closure (concrete __closure_N lost ⇒
        // arity unknown, e.g. a `callable`/`\Closure` param): the fixed-arity
        // fill below can't apply. Route to a trampoline that switches on the
        // runtime arg count and calls the fn ptr with EXACTLY that many slots.
        $dynSpread = -1;
        foreach ($iv->args as $si => $sa) {
            if ($sa->kind === Node::KIND_SPREAD) { $dynSpread = $si; break; }
        }
        if ($dynSpread !== -1 && !$known) {
            return $out . $this->emitDynClosureSpread($struct, $iv->args, $dynSpread, $n->type);
        }
        // Running param index — diverges from the loop key once a spread has
        // expanded into multiple positional slots.
        $pi = 0;
        $padDrops = '';
        $erasedArgDrops = '';
        /** @var array<int, array{0: string, 1: string}> $heldArgs [word, release flavor] of the temporaries a refused
         *  later argument must give back before it throws */
        $heldArgs = [];
        /** @var string[] $intArgBoxes */
        $intArgBoxes = [];
        /** @var string[] $argRegs the argument words, in call order */
        $argRegs = [];
        $this->closurePackNode = null;
        $callArgs = $known
            ?$this->closureVariadicPack($iv->args, $fn, $capCnt) : $iv->args;
        $packNode = $this->closurePackNode;
        $packTarget = $this->closurePackTarget;
        // A known closure that reads func_get_args() takes its surplus arguments through
        // the overflow channel ({@see EmitLlvm::faPush}), not as extra call operands.
        $faSurplus = $known && $dynSpread === -1 && ($this->sigs->usesFuncArgs[$fn] ?? false)
            && !\in_array(true, $this->sigs->variadicParams[$fn] ?? [], true);
        $faDeclared = \count($calleeParams) - $capCnt;
        $spreadPack = '';
        foreach ($callArgs as $a) {
            if ($faSurplus && $pi >= $faDeclared) { continue; }
            // Argument unpacking `$fn(...$arr)`: expand the array across the
            // closure's remaining declared params (fixed-arity), boxing each
            // scalar element per the uniform closure ABI. A DYNAMIC callee has
            // no static arity — the indirect call builds its own signature and
            // the closure struct carries no arity, so a spread can't be
            // materialized (padding an indirect call is UB). Fail loud rather
            // than emit the corrupt arg list the old no-op `visitSpread` left.
            if ($a->kind === Node::KIND_SPREAD) {
                if (!$known) {
                    throw new \RuntimeException('spread into a dynamic callable of unknown arity is unsupported');
                }
                $out .= $this->emitSpreadOperand($a->operand);
                $arr = $this->lastValue;
                $spreadPack = $arr;
                $elemType = $a->operand->type->element ?? null;
                // Declared ARGUMENT arity — the captures are not call slots.
                $nparams = \count($calleeParams) - $capCnt;
                $base = $pi;
                // The array may be shorter than the declared arity: a closure with an
                // optional parameter pads what is missing from the arity pair.
                $spreadLen = $this->ssa->allocReg();
                $out .= '  ' . $spreadLen . ' = call i64 @__mir_array_live_len(ptr ' . $arr . ")\n";
                $spreadCnt = $this->ssa->allocReg();
                $out .= '  ' . $spreadCnt . ' = add i64 ' . $spreadLen . ', ' . (string)$base . "\n";
                $spVi = -1;
                foreach ($this->sigs->variadicParams[$fn] ?? [] as $vk => $isVar) {
                    if ($isVar) { $spVi = (int)$vk; break; }
                }
                $spVpos = $spVi - $capCnt;
                $spDefs = $this->sigs->paramDefaults[$fn] ?? [];
                // A string key of the array binds the parameter of that name, an omitted one before it takes its default.
                $spNames = $this->sigs->paramNames[$fn] ?? [];
                $spHit = [];
                $spNpos = '';
                $spByName = $spNames !== [] && $this->spreadMayBeKeyed($a->operand->type);
                if ($spByName) {
                    $byK = [];
                    for ($q = $pi; $q < $nparams; $q = $q + 1) {
                        if ($spVi >= 0 && $q >= $spVpos) { break; }
                        $qn = $spNames[$capCnt + $q] ?? '';
                        if ($qn !== '') { $byK[$q] = $qn; }
                    }
                    [$hs, $spHit, $spNpos] = $this->emitSpreadNameHits($arr, $byK, $spreadLen);
                    $out .= $hs;
                    if ($spVi < 0) { $out .= $this->emitSpreadUnknownNameCheck($arr, $spreadLen, $spNpos, $spHit, $byK); }
                }
                while ($pi < $nparams) {
                    if ($spVi >= 0 && $pi === $spVpos) {
                        // The rest of the array, renumbered, is the ONE vec the variadic takes.
                        $tel = $calleeParams[$spVi]->element ?? null;
                        if ($tel === null || $tel->kind === Type::KIND_UNKNOWN) { $tel = Type::cell(); }
                        $packTy = Type::vec($tel);
                        $srcI = $this->ssa->allocReg();
                        $out .= '  ' . $srcI . ' = ptrtoint ptr ' . $arr . " to i64\n";
                        $this->lastValue = $srcI;
                        $this->lastValueType = 'i64';
                        $out .= $this->emitCellArrayToTyped($packTy, true, (string)($pi - $base), '',
                            $spByName ? \array_values($byK) : null);
                        $packReg = $this->lastValue;
                        $out .= $this->closureArgRepr($packTy, $calleeParams[$spVi]);
                        $erasedArgDrops .= $this->rcReleaseReg($packReg, $this->discardReleaseFlavor($packTy));
                        $argList .= ', i64 ' . $this->lastValue;
                        $argTypes .= ', i64';
                        $pi = $pi + 1;
                        continue;
                    }
                    $has = '';
                    $ev = $this->ssa->allocReg();
                    $out .= '  ' . $ev . ' = call i64 @__mir_array_value_at(ptr ' . $arr
                          . ', i64 ' . (string)($pi - $base) . ")\n";
                    if (isset($spHit[$pi])) {
                        $posHas = $this->ssa->allocReg();
                        $out .= '  ' . $posHas . ' = icmp ugt i64 ' . $spNpos . ', ' . (string)($pi - $base) . "\n";
                        $nw = $this->ssa->allocReg();
                        $out .= '  ' . $nw . ' = load i64, ptr ' . $spHit[$pi][1] . "\n";
                        $byName = $this->ssa->allocReg();
                        $out .= '  ' . $byName . ' = select i1 ' . $spHit[$pi][0] . ', i64 ' . $nw . ', i64 ' . $ev . "\n";
                        $pick = $this->ssa->allocReg();
                        $out .= '  ' . $pick . ' = select i1 ' . $posHas . ', i64 ' . $ev . ', i64 ' . $byName . "\n";
                        $ev = $pick;
                        $has = $this->ssa->allocReg();
                        $out .= '  ' . $has . ' = or i1 ' . $posHas . ', ' . $spHit[$pi][0] . "\n";
                    }
                    if (($spDefs[$capCnt + $pi] ?? null) === null) {
                        $short = $this->ssa->allocReg();
                        if ($has !== '') {
                            $out .= '  ' . $short . ' = xor i1 ' . $has . ", true\n";
                        } else {
                            $out .= '  ' . $short . ' = icmp ule i64 ' . $spreadLen . ', ' . (string)($pi - $base) . "\n";
                        }
                        $out .= $this->emitThrowIf($short, 'ArgumentCountError', 'Too few arguments to function {closure}()');
                    }
                    if ($elemType !== null && $elemType->kind !== Type::KIND_CELL
                        && $this->isCellBoxableArg($elemType)) {
                        $this->lastValue = $ev;
                        $this->lastValueType = 'i64';
                        $out .= $this->boxToCell($elemType);
                        $ev = $this->lastValue;
                    }
                    if ($has !== '' && ($spDefs[$capCnt + $pi] ?? null) !== null) {
                        $dnode = $spDefs[$capCnt + $pi];
                        $out .= $this->emitNode($dnode);
                        $out .= $this->closureArgRepr($dnode->type, $calleeParams[$capCnt + $pi] ?? null, $dnode);
                        $dv = $this->lastValue;
                        $sel = $this->ssa->allocReg();
                        $out .= '  ' . $sel . ' = select i1 ' . $has . ', i64 ' . $ev . ', i64 ' . $dv . "\n";
                        $ev = $sel;
                    }
                    if ($calleeRefs[$capCnt + $pi] ?? false) {
                        // A by-ref param dereferences what it is handed: a REF element binds its box
                        // (a cell param), anything else a scratch slot holding the value (php's
                        // temporary) — the same binding {@see emitSpreadFill} gives a named callee.
                        $rs = $this->ssa->allocReg();
                        $out .= '  ' . $rs . " = alloca i64\n";
                        $out .= '  store i64 ' . $ev . ', ptr ' . $rs . "\n";
                        $ra = $this->ssa->allocReg();
                        $out .= '  ' . $ra . ' = ptrtoint ptr ' . $rs . " to i64\n";
                        $ev = $ra;
                        $rpt = $calleeParams[$capCnt + $pi] ?? null;
                        if ($rpt === null || $rpt->kind === Type::KIND_CELL || $rpt->kind === Type::KIND_UNKNOWN) {
                            $rw = $this->ssa->allocReg();
                            $out .= '  ' . $rw . ' = call i64 @__mir_array_raw_value_at(ptr ' . $arr
                                  . ', i64 ' . (string)($pi - $base) . ")\n";
                            $tg = $this->ssa->allocReg();
                            $out .= '  ' . $tg . ' = and i64 ' . $rw . ', ' . (string)(~\Compile\MemoryAbi::CELL_PAYLOAD_MASK) . "\n";
                            $isr = $this->ssa->allocReg();
                            $out .= '  ' . $isr . ' = icmp eq i64 ' . $tg . ', ' . (string)\Compile\MemoryAbi::CELL_REF_TAG_BITS . "\n";
                            $bx = $this->ssa->allocReg();
                            $out .= '  ' . $bx . ' = and i64 ' . $rw . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                            $sel = $this->ssa->allocReg();
                            $out .= '  ' . $sel . ' = select i1 ' . $isr . ', i64 ' . $bx . ', i64 ' . $ra . "\n";
                            $ev = $sel;
                        }
                    }
                    $argList .= ', i64 ' . $ev;
                    $argTypes .= ', i64';
                    $pi = $pi + 1;
                }
                $spreadDefaults = $this->sigs->paramDefaults[$fn] ?? [];
                $hasOpt = false;
                foreach ($spreadDefaults as $di => $dv) {
                    if ($di >= $capCnt && $dv !== null) { $hasOpt = true; }
                }
                if ($hasOpt) {
                    if ($spByName) {
                        $spreadCnt = $this->ssa->allocReg();
                        $out .= '  ' . $spreadCnt . ' = add i64 0, ' . (string)$nparams . "\n";
                    }
                    $out .= $this->cloArityStoreReg($spreadCnt, '@manticore_' . $this->mangle($fn));
                }
                continue;
            }
            // A BY-REF callback param (`array_walk($a, function (&$v) {...})`)
            // takes the ADDRESS of the caller's slot, exactly like the named-call
            // path below: the closure body stores `%arg.<name>` raw and treats it
            // as a ref-local, so handing it a boxed VALUE made it dereference
            // NaN-boxed tag bits. Without this the callee's writes vanished (a
            // silently dropped mutation) or crashed.
            if (($calleeRefs[$capCnt + $pi] ?? false)) {
                // A cell lvalue handed to a raw-typed by-ref param, or a raw
                // lvalue to a cell param: the same scratch-and-write-back the
                // named-call path takes ({@see emitByRefCellUnboxArg},
                // {@see emitByRefCellBox}) — handing over the slot itself made
                // `$f($cellLocal)` on `array &$a` dereference the tag bits.
                $rpi = $capCnt + $pi;
                if ($this->isByRefAddressable($a) && $this->byRefNeedsCellUnbox($a, $calleeParams, $rpi)) {
                    // a user closure's scalar parameter refuses php's null, as a function's does
                    // (an implicitly nullable `int &$p = null` takes it)
                    $errCtx = $this->frame->isPrelude ? '' : '{closure}(): Argument #' . (string)($pi + 1)
                        . ' ($' . (string)($this->sigs->paramNames[$fn][$rpi] ?? '') . ') ';
                    $out .= $this->emitByRefCellUnboxArg($a, $calleeParams[$rpi] ?? null, $errCtx,
                        ($this->sigs->paramDefaults[$fn][$rpi] ?? null) instanceof \Compile\Mir\NullConst);
                    $invReboxSlots[] = $this->refBoxSlot;
                    $invReboxTmps[] = $this->refBoxTmp;
                } elseif ($this->isByRefAddressable($a) && $this->byRefNeedsCellBox($a, $calleeParams, $rpi)) {
                    $out .= $this->emitByRefCellBox($a);
                    $invBoxSlots[] = $this->refBoxSlot;
                    $invBoxTmps[] = $this->refBoxTmp;
                    $invBoxTypes[] = $a->type;
                } elseif ($this->isByRefAddressable($a)) {
                    $out .= $this->byRefAddrOf($a);
                } elseif (!$this->frame->isPrelude && !$iv->byValue && VivifyRefArgs::isSendValue($a)) {
                    $out .= $this->emitNode($a);
                    $af = $this->freshRcArgFlavor($a) ?: ($this->isFreshStringTemp($a) ? 'str' : '');
                    if ($af !== '') {
                        $out .= $this->coerceToI64();
                        $out .= $this->rcReleaseReg($this->lastValue, $af);
                    }
                    $out .= $this->releaseHeldArgs($heldArgs);
                    $out .= $this->emitThrowIf('true', 'Error', '{closure}(): Argument #' . (string)($pi + 1)
                        . ' ($' . (string)($this->sigs->paramNames[$fn][$rpi] ?? '') . ') could not be passed by reference');
                    $this->lastValue = '0';
                    $this->lastValueType = 'i64';
                } else {
                    // Not an lvalue — back it with a throwaway slot so the
                    // callee's write lands somewhere (PHP discards it).
                    $out .= $this->emitRefValueSlot($a, $calleeParams[$capCnt + $pi] ?? null, -1, $pi);
                    $padDrops .= $this->lastRefSlotDrop;
                    $af = $this->freshRcArgFlavor($a) ?: ($this->isFreshStringTemp($a) ? 'str' : '');
                    if ($af !== '' && $this->lastRefSlotDrop === '') {
                        // a later argument php refuses throws before the call: the temporary in this slot goes then
                        $slot = $this->lastValue;
                        $sp = $this->ssa->allocReg();
                        $word = $this->ssa->allocReg();
                        $out .= '  ' . $sp . ' = inttoptr i64 ' . $slot . " to ptr\n  " . $word . ' = load i64, ptr ' . $sp . "\n";
                        $heldArgs[] = [$word, $af];
                        $this->lastValue = $slot;
                    }
                }
                $out .= $this->coerceToI64();
                $argList .= ', i64 ' . $this->lastValue;
                $argTypes .= ', i64';
                $pi = $pi + 1;
                continue;
            }
            // A DYNAMIC callee whose slot $pi some closure declares by-ref: the
            // operand has to be able to be either. Both are materialized and a
            // `select` on the runtime mask bit picks one — a branch would buy
            // nothing, since the value operand must be computed regardless (an
            // argument is evaluated exactly once, `$f($i++)` included).
            if ($dynMask !== '' && ($refGate & (1 << $pi)) !== 0) {
                $out .= $this->emitDynByRefArg($a, $dynMask, $pi, $dynRawMask, $dynFp, !$iv->byValue && VivifyRefArgs::isSendValue($a), $heldArgs);
                $erasedArgDrops .= $this->dynRefDrop;
                if ($this->dynRefHeld !== '') { $heldArgs[] = [$this->dynRefHeld, 'cell']; }
                $argList .= ', i64 ' . $this->lastValue;
                $argRegs[] = $this->lastValue;
                $argTypes .= ', i64';
                if ($this->dynRefTmp !== '') {
                    $dynReboxSlots[] = $this->dynRefSlot;
                    $dynReboxTmps[] = $this->dynRefTmp;
                    $dynReboxBits[] = $this->dynRefBit;
                    $dynReboxUnbox[] = $this->dynRefUnbox;
                }
                $pi = $pi + 1;
                continue;
            }
            $out .= $this->emitNode($a);
            $pt = $calleeParams[$capCnt + $pi] ?? null;
            $ownsBox = $this->closureArgOwnsBox($a->type, $known ? $pt : null);
            // An owned temp argument (`$g(new O)`, a call result, a literal, an
            // erased array a declared-`array` callee handed back) is given back
            // once the closure returns: a closure BORROWS its params, retaining
            // what it keeps. A box the call site owns consumed it instead.
            $af = $ownsBox ? '' : $this->freshRcArgFlavor($a);
            if ($known && !$ownsBox && $this->enumOrdinalsIntoErased($a->type, $pt)
                && $a->type->element !== null && $this->isEnumType($a->type->element)) {
                // Enum ordinals into a bare-`array` closure param (#513): the
                // rebuild consumes an owned temp and is itself the call's temp.
                $out .= $this->rebuildEnumOrdinals($a);
                $af = $this->discardReleaseFlavor(Type::vec(Type::cell()));
            }
            if ($packNode !== null && $a === $packNode && $packTarget !== null) {
                // The cell-built pack is rebuilt into the typed vec, MOVING
                // every value: its bare buffer is dead now, and the rebuilt vec
                // is the temp the callee borrows.
                $out .= $this->coerceToPtr();
                $packSrc = $this->lastValue;
                $out .= $this->emitCellArrayToTyped($packTarget);
                $out .= '  call void @__mir_array_release_buf(ptr ' . $packSrc . ")\n";
                $af = $this->discardReleaseFlavor($packTarget);
            }
            if ($af !== '') {
                $sv = $this->lastValue;
                $st = $this->lastValueType;
                $out .= $this->coerceToI64();
                $erasedArgDrops .= $this->rcReleaseReg($this->lastValue, $af);
                $heldArgs[] = [$this->lastValue, $af];
                $this->lastValue = $sv;
                $this->lastValueType = $st;
            }
            // One representation for a known and a dynamic callee
            // ({@see closureArgRepr}); only a KNOWN cell param refines it.
            $out .= $this->closureArgRepr($a->type, $known ? $pt : null, $a);
            if ($ownsBox) {
                $erasedArgDrops .= $this->cellBoxTempDrop($a->type, $this->lastValue, $a);
                $heldArgs[] = [$this->lastValue, 'cell'];
            }
            // The box an INT arg became is this call site's own ({@see
            // EmitLlvmBuiltins::cellBoxTempDrop}): given back once the callee ran.
            if ($a->type->kind === Type::KIND_INT && $this->isCellBoxableArg($a->type)) {
                $intArgBoxes[] = $this->lastValue;
            }
            $argList .= ', i64 ' . $this->lastValue;
            $argRegs[] = $this->lastValue;
            $argTypes .= ', i64';
            $pi = $pi + 1;
        }
        // The closure invoke pushes on ARITY, not on identity: a known callee is
        // asked directly, and for a dynamic one no target name exists at this
        // site, so the channel is armed whenever the module has any func-args
        // callee at all. {@see EmitLlvm::faPop} makes over-arming safe.
        $faN = \count($iv->args);
        // A closure call is a frame of its own in a trace (`{closure}`).
        $btClosure = $this->rt->needsBacktrace;
        if ($btClosure) { $out .= $this->btPush('{closure}', $n->line); }
        $out .= $known
            ? $this->faPush($fn, $faN, $faSurplus || $spreadPack !== '' ? $iv->args : [], $capCnt, $spreadPack)
            : ($this->rt->needsFuncArgs
                ? '  store i64 ' . (string)$faN . ", ptr @__mir_fa_argc\n" : '');
        $reg = $this->ssa->allocReg();
        $fpReg = '';
        $callDrops = '';
        if ($known) {
            // The closure ABI carries no arity, so a trailing param the call
            // omits must be supplied here, exactly as a named call pads it:
            // the entry reads every declared slot, and an omitted one was
            // whatever the register held (`$f(3)` on `int $k = 5` saw 0; a
            // by-ref `&$m = null` wrote through garbage and SIGSEGVed).
            $out .= $this->emitClosureDefaultPad($fn, $capCnt, $pi);
            $out .= '  ' . $reg . ' = call i64 @manticore_' . $this->mangle($fn) . '(' . $argList
                  . $this->lastPadArgs . ")\n";
            $callDrops = $padDrops . $this->lastPadDrops;
        } elseif ($dynSpread === -1 && !$this->frame->isPrelude
            && ($this->closurePadCandidates($pi) !== [] || $this->closurePackCandidates($pi) !== [])) {
            $fpi = $dynFp;
            if ($fpi === '') {
                $fpi = $this->ssa->allocReg();
                $out .= '  ' . $fpi . ' = load i64, ptr ' . $struct . "\n";
            }
            $fpReg = $fpi;
            if (\count($argRegs) === $pi) { $out .= $this->emitDynFuncArgsSurplus($fpi, $argRegs); }
            $out .= $this->emitDynClosurePaddedCall($fpi, $argList, $argTypes, $pi, $struct, $argRegs);
            $callDrops = $padDrops;
            $reg = $this->lastValue;
        } else {
            // Dynamic dispatch: load the fn ptr from struct slot 0 and call
            // indirectly (the callee is a `Closure`-typed value whose
            // concrete __closure_N isn't known statically).
            $fpi = $dynFp;
            if ($fpi === '') {
                $fpi = $this->ssa->allocReg();
                $out .= '  ' . $fpi . ' = load i64, ptr ' . $struct . "\n";
            }
            $fpReg = $fpi;
            if ($dynSpread === -1 && \count($argRegs) === $pi) { $out .= $this->emitDynFuncArgsSurplus($fpi, $argRegs); }
            $fp = $this->ssa->allocReg();
            $out .= '  ' . $fp . ' = inttoptr i64 ' . $fpi . " to ptr\n";
            // The arity channel, stored LAST so no argument's own call can
            // overwrite it ({@see EmitLlvmModule::closureArityPrologue}).
            $out .= $this->cloArityStore($fpi, $pi);
            $out .= '  ' . $reg . ' = call i64 (' . $argTypes . ') ' . $fp . '(' . $argList . ")\n";
            $callDrops = $padDrops;
        }
        if ($btClosure) { $out .= $this->btPop(); }
        $out .= $this->faPop();
        $out .= $this->emitDynByRefRebox($dynReboxSlots, $dynReboxTmps, $dynReboxBits, $dynReboxUnbox);
        $out .= $this->emitByRefCellRebox($invReboxSlots, $invReboxTmps);
        $bi = 0;
        foreach ($invBoxTmps as $btmp) {
            $out .= $this->emitByRefCellWriteBack($btmp, $invBoxSlots[$bi], $invBoxTypes[$bi]);
            $bi = $bi + 1;
        }
        // The call's temps go only once a by-ref result has been read: the address may point into one.
        foreach ($intArgBoxes as $ib) { $callDrops .= $this->rcReleaseReg($ib, 'cell'); }
        $callDrops .= $erasedArgDrops;
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        // A by-REFERENCE closure returns the ADDRESS of an lvalue rather than a
        // value ({@see EmitLlvmModule::emitReturn} takes byRefAddrOf BEFORE the
        // uniform-ABI boxing). Under `rawRefCall` — a `$r = &$c()` binding —
        // that address IS the result; in value context it has to be deref'd
        // once. A KNOWN callee answers from its sig; a dynamic one is decided at
        // run time from its fn pointer, exactly as the by-ref PARAM mask is
        // ({@see closureRefMaskChain}, and sharing its module-local limit).
        $refRet = $known ? (bool)($this->sigs->returnsByRef[$fn] ?? false) : false;
        $dynRef = !$known && $fpReg !== '' && $this->anyClosureReturnsByRef();
        if ($refRet) {
            if ($this->rawRefCall) {
                if ($n->type->kind === Type::KIND_CELL) {
                    $this->markCellOpaque($this->lastValue);
                }
                return $out . $callDrops;
            }
            $out .= $this->byRefReturnReadIr($reg, $n->type) . $callDrops;
            if ($n->type->kind === Type::KIND_CELL) {
                $this->markCellOpaque($this->lastValue);
            }
            return $out;
        }
        if ($dynRef) {
            $out .= $this->closureReturnsByRefChain($fpReg);
            $isRef = $this->lastValue;
            if ($this->rawRefCall) {
                // The binding needs an address either way. A callee that does
                // NOT return by reference yields a value, and php's answer there
                // is a COPY — spill it so the alias points at a private slot
                // instead of at whatever the value's bits would address.
                $sp = $this->ssa->allocReg();
                $out .= '  ' . $sp . " = alloca i64\n";
                $out .= '  store i64 ' . $reg . ', ptr ' . $sp . "\n";
                $spI = $this->ssa->allocReg();
                $out .= '  ' . $spI . ' = ptrtoint ptr ' . $sp . " to i64\n";
                $sel = $this->ssa->allocReg();
                $out .= '  ' . $sel . ' = select i1 ' . $isRef . ', i64 ' . $reg
                      . ', i64 ' . $spI . "\n";
                $this->lastValue = $sel;
                $this->lastValueType = 'i64';
                if ($n->type->kind === Type::KIND_CELL) {
                    $this->markCellOpaque($this->lastValue);
                }
                return $out . $callDrops;
            }
            // Value context: only the by-ref arm may dereference — the other
            // arm's word is a plain value and inttoptr'ing it would fault.
            $dL = $this->ssa->allocLabel('rr.deref');
            $vL = $this->ssa->allocLabel('rr.val');
            $eL = $this->ssa->allocLabel('rr.end');
            // Joined through a SLOT, not a phi: the retain below opens basic
            // blocks of its own, so `%rr.deref` is not the predecessor that
            // reaches the join and a phi naming it would be invalid IR.
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . " = alloca i64\n";
            $out .= '  br i1 ' . $isRef . ', label %' . $dL . ', label %' . $vL . "\n";
            $out .= $dL . ":\n";
            $out .= $this->byRefReturnReadIr($reg, $n->type);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $eL . "\n";
            $out .= $vL . ":\n";
            // The uniform-ABI unbox belongs to THIS arm only: a by-ref return
            // never went through boxToCell, so unboxing the joined value would
            // corrupt the other one.
            $vv = $reg;
            if ($unboxResult && $this->isCellScalarParam($n->type)) {
                $this->lastValue = $reg;
                $this->lastValueType = 'i64';
                $out .= $this->unboxCellToType($n->type);
                $out .= $this->coerceToI64();
                $vv = $this->lastValue;
            }
            $out .= '  store i64 ' . $vv . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $eL . "\n";
            $out .= $eL . ":\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = load i64, ptr ' . $slot . "\n" . $callDrops;
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            if ($n->type->kind === Type::KIND_FLOAT) {
                $rf = $this->ssa->allocReg();
                $out .= '  ' . $rf . ' = bitcast i64 ' . $r . " to double\n";
                $this->lastValue = $rf;
                $this->lastValueType = 'double';
            }
            if ($n->type->kind === Type::KIND_CELL) {
                $out .= $this->boxInvokeResultIr();
                $this->markCellOpaque($this->lastValue);
            } elseif ($n->type->kind === Type::KIND_OBJ || $n->type->kind === Type::KIND_CLOSURE) {
                $out .= $this->unboxNullObjResultIr();
            }
            return $out;
        }
        $out .= $callDrops;
        // The closure returned a scalar as a tagged cell (uniform ABI). Unbox
        // to the invoke's static type — a known closure types it from the sig
        // (string/int/float/…); a dynamic one is cell ({@see inferInvoke}) and
        // stays boxed. A non-scalar (array/obj) result rode raw → no unbox.
        if ($unboxResult && $this->isCellScalarParam($n->type)) {
            $out .= $this->unboxCellToType($n->type);
        }
        // …while an array / object result rides RAW. A cell-typed invoke (a
        // closure out of a `vec[closure]` of mixed returns) read that pointer as
        // a double: box it by its allocator magic. The closure's +1 moves into
        // the cell. A tagged scalar passes through.
        if ($n->type->kind === Type::KIND_CELL) {
            $out .= $this->boxInvokeResultIr();
            $this->markCellOpaque($this->lastValue);
        } elseif ($n->type->kind === Type::KIND_OBJ || $n->type->kind === Type::KIND_CLOSURE) {
            $out .= $this->unboxNullObjResultIr();
        }
        return $out;
    }

    /**
     * The cell of a closure call's result (lastValue). Under the uniform ABI a
     * scalar comes back already tagged (a float 0.0 is the word 0) and an array /
     * object / closure RAW; a null object is returned as the tagged NULL cell by
     * its producer ({@see EmitLlvmModule::emitReturn}), so a raw word is a
     * container, boxed by its allocator magic, or the float 0.0 — never a null.
     */
    private function boxInvokeResultIr(): string
    {
        $out = $this->coerceToI64();
        $raw = $this->lastValue;
        $out .= $this->boxUnknownShallowIr();
        // The probe reads a 0 word as the raw int 0; as a tagged result it is 0.0.
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = icmp eq i64 ' . $raw . ", 0\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = select i1 ' . $z . ', i64 0, i64 ' . $this->lastValue . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * A typed object result of a closure call: the producer's tagged NULL cell
     * back to the raw null pointer a typed consumer reads.
     */
    private function unboxNullObjResultIr(): string
    {
        $out = $this->coerceToI64();
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = icmp eq i64 ' . $this->lastValue . ', ' . (string)\Compile\MemoryAbi::CELL_NULL . "\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = select i1 ' . $z . ', i64 0, i64 ' . $this->lastValue . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Pad the trailing params of closure `$cname` a call of `$argc` arguments
     * omits, under the uniform closure ABI: a by-value default is boxed the way
     * a written argument is, a by-ref one is backed by a throwaway slot seeded
     * with the default whose post-call release ({@see omittedRefSlotDrop})
     * lands in `lastPadDrops`. The suffix lands in `lastPadArgs`, one `, i64`
     * default (php refuses that call; nothing is invented for it).
     */
    private function emitClosureDefaultPad(string $cname, int $capCnt, int $argc): string
    {
        $this->lastPadArgs = '';
        $this->lastPadDrops = '';
        $ptypes = $this->sigs->paramTypes[$cname] ?? [];
        $pdefs = $this->sigs->paramDefaults[$cname] ?? [];
        $refs = $this->sigs->refParams[$cname] ?? [];
        $vars = $this->sigs->variadicParams[$cname] ?? [];
        $out = '';
        $i = $capCnt + $argc;
        $n = \count($ptypes);
        while ($i < $n) {
            $pt = $ptypes[$i];
            if ($vars[$i] ?? false) {
                // An omitted variadic is an EMPTY pack, never a missing slot:
                // the entry reads its one vec param unconditionally.
                $out .= $this->emitNode(new ArrayLit([], $pt));
                $out .= $this->coerceToI64();
                $this->lastPadArgs .= ', i64 ' . $this->lastValue;
                break;
            }
            $def = $pdefs[$i] ?? null;
            if ($def === null) { break; }
            if ($refs[$i] ?? false) {
                $tmp = $this->ssa->allocReg();
                $out .= '  ' . $tmp . " = alloca i64\n";
                $out .= $this->emitNode($def);
                $out .= $this->coerceToI64();
                $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $tmp . "\n";
                $addr = $this->ssa->allocReg();
                $out .= '  ' . $addr . ' = ptrtoint ptr ' . $tmp . " to i64\n";
                $this->lastPadArgs .= ', i64 ' . $addr;
                $this->lastPadDrops .= $this->omittedRefSlotDrop($tmp, $pt);
            } else {
                $out .= $this->emitNode($def);
                $out .= $this->closureArgRepr($def->type, $pt, $def);
                if ($this->closureArgOwnsBox($def->type, $pt)) {
                    $this->lastPadDrops .= $this->cellBoxTempDrop($def->type, $this->lastValue, $def);
                }
                $this->lastPadArgs .= ', i64 ' . $this->lastValue;
            }
            $i = $i + 1;
        }
        return $out;
    }

    /**
     * A known closure's variadic takes ONE vec param, and nothing else packs
     * it: the trailing arguments from its position on become a single array
     * literal of the param's type (the literal emitter boxes each element for
     * a `mixed` pack), exactly as {@see LowerFns::defaultFillArgs} packs a
     * named call. Fewer arguments than that are left to
     * {@see emitClosureDefaultPad}, which hands the variadic an empty pack.
     *
     * @param Node[] $args
     * @return Node[]
     */
    private function closureVariadicPack(array $args, string $cname, int $capCnt): array
    {
        $vars = $this->sigs->variadicParams[$cname] ?? [];
        $ptypes = $this->sigs->paramTypes[$cname] ?? [];
        $vi = -1;
        foreach ($vars as $i => $isVar) {
            if ($isVar) { $vi = $i; break; }
        }
        $vpos = $vi - $capCnt;
        if ($vi < 0 || $vpos < 0 || \count($args) <= $vpos) { return $args; }
        $out = [];
        $elems = [];
        foreach ($args as $k => $a) {
            if ($k < $vpos) {
                // A spread over the fixed params expands across them; the pack cannot follow.
                if ($a->kind === Node::KIND_SPREAD) { return $args; }
                $out[] = $a;
            } else {
                $elems[] = new ArrayElement_(null, $a);
            }
        }
        // An untyped pack (`...$r`, element `unknown`) is read back as cells by
        // the body, so its literal boxes every element; a typed one stays raw.
        $pt = $ptypes[$vi];
        $el = $pt->element;
        $this->closurePackNode = null;
        $this->closurePackTarget = null;
        if ($el === null || $el->kind === Type::KIND_UNKNOWN) { $pt = Type::vec(Type::cell()); }
        // A TYPED pack whose elements do not all carry the element's own kind
        // (a `mixed` call result into `string ...$r`) is built as cells and
        // rebuilt into the typed vec at the de-cellify boundary
        // ({@see emitCellArrayToTyped}), the one a cell array bound to a typed
        // slot takes. Stored raw, a cell word became a string pointer.
        $lit = null;
        if ($el !== null && $this->needsDeCellify($pt, Type::vec(Type::cell()))) {
            foreach ($elems as $e) {
                if ($e->value->type->kind !== $el->kind) {
                    $lit = new ArrayLit($elems, Type::vec(Type::cell()));
                    $this->closurePackNode = $lit;
                    $this->closurePackTarget = $pt;
                    break;
                }
            }
        }
        $out[] = $lit ?? new ArrayLit($elems, $pt);
        return $out;
    }

    /** The cell-built pack of the latest {@see closureVariadicPack}, and the
     *  typed vec it is rebuilt into; null when the pack was built typed. */
    private ?ArrayLit $closurePackNode = null;
    private ?Type $closurePackTarget = null;

    /**
     * The uniform closure ABI's representation of one by-value argument of
     * type `$at` already in `lastValue` — ONE contract for a known and a
     * dynamic callee, a written argument and a padded default alike:
     *
     *  - a scalar or string crosses as its tagged cell;
     *  - an rc object (an object union too) and a closure value cross as the
     *    object cell, by pointer — nothing is counted, the callee borrows;
     *  - an array crosses as the array cell, by pointer, its element hint
     *    stamped from the static type when the buffer has none, so a cell
     *    reader decodes its raw words ({@see boxArrayShallow} without the
     *    count);
     *  - anything else (an erased word, an enum ordinal, a struct) crosses as
     *    it is.
     *
     * The callee's DECLARED param decides what it reads: a cell param keeps
     * the cell, a typed one unboxes at entry ({@see EmitLlvmModule}'s closure
     * prologue — a scalar by tag, a pointer by mask). Raw, a `mixed` param's
     * retain skipped the word, and `fn ($i) => $i` handed back an uncounted
     * row that array_map's result then shared with its source.
     *
     * The one place the callee's param refines the box: a KNOWN cell param
     * receiving a concrete-scalar array whose hint cannot describe it gets the
     * rebuilt cell array ({@see boxToCell}) — the caller owns that box and
     * drops it after the call ({@see closureArgOwnsBox}).
     */
    private function closureArgRepr(Type $at, ?Type $pt, ?Node $src = null): string
    {
        if ($this->closureArgOwnsBox($at, $pt)) { return $this->boxToCell($at, $src); }
        // an enum case rides as its ordinal; an erased param needs the case singleton
        if ($this->isEnumType($at) && ($pt === null || $pt->kind === Type::KIND_CELL || $pt->kind === Type::KIND_UNKNOWN)) {
            return $this->shallowBoxToCell($at);
        }
        if ($this->isCellBoxableArg($at) || $this->isClosureValueType($at)
            || $this->own->condFlavor($at) === 'obj') {
            return $this->boxToCell($at);
        }
        if ($at->isArray()) {
            $el = $at->element;
            if ($el !== null && $el->kind !== Type::KIND_CELL && $el->kind !== Type::KIND_UNKNOWN) {
                $sh = $this->boxArrayShallow($el, 'uncounted');
                if ($sh !== null) { return $sh; }
            }
            $out = $this->coerceToPtr();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_box_array(ptr ' . $this->lastValue . ")\n";
            $ret = $this->finishI64($out, $r);
            $this->markCellBoxed($this->lastValue);
            return $ret;
        }
        return $this->coerceToI64();
    }

    /**
     * Does {@see closureArgRepr} hand a KNOWN cell param a box this call site
     * owns (a concrete-scalar array, rebuilt or retained into its cell)? Then
     * the source temp is consumed by the box ({@see cellifySourceFlavor}) and
     * the box is dropped after the call ({@see cellBoxTempDrop}).
     */
    private function closureArgOwnsBox(Type $at, ?Type $pt): bool
    {
        return $pt !== null && $pt->kind === Type::KIND_CELL
            && $at->isArray() && $this->hasConcreteScalarElem($at);
    }
    /**
     * The module's closures a DYNAMIC invoke of `$argc` arguments may reach
     * with a default left to pad — name => capture count. Empty for a module
     * without such a closure, and then the invoke is emitted as it always was.
     *
     * @return array<string, int>
     */
    private function closurePadCandidates(int $argc): array
    {
        $out = [];
        foreach ($this->closureCaptures as $cname => $capCnt) {
            $i = $capCnt + $argc;
            $pdefs = $this->sigs->paramDefaults[$cname] ?? [];
            if ($i >= \count($this->sigs->paramTypes[$cname] ?? [])) { continue; }
            if (($pdefs[$i] ?? null) === null
                && !($this->sigs->variadicParams[$cname][$i] ?? false)) { continue; }
            $out[$cname] = $capCnt;
        }
        return $out;
    }

    /**
     * A dynamic closure call that may omit a defaulted param: the fn ptr is
     * compared against every {@see closurePadCandidates} closure, a match is
     * called DIRECTLY with its defaults padded (and its by-ref pad slots
     * released after), anything else takes the plain indirect call. The result
     * joins through a slot and is left in `lastValue`.
     */
    /** Store the closure arity pair for a dynamic call of `$argc` arguments
     *  through fn word `$fpi` ({@see EmitLlvmModule::closureArityPrologue}).
     *  The module-local pad chain below still serves a caller that can name
     *  the closures (it also drops an omitted by-ref default's slot); the
     *  pair is what a PRELUDE caller, which may not, relies on. */
    private function cloArityStoreReg(string $cntReg, string $fnSym): string
    {
        $this->rt->needsCloArgc = true;
        $fp = $this->ssa->allocReg();
        return '  store i64 ' . $cntReg . ", ptr @__mir_clo_argc\n"
             . '  ' . $fp . ' = ptrtoint ptr ' . $fnSym . " to i64\n"
             . '  store i64 ' . $fp . ", ptr @__mir_clo_fp\n";
    }

    private function cloArityStore(string $fpi, int $argc): string
    {
        $this->rt->needsCloArgc = true;
        return '  store i64 ' . (string)$argc . ", ptr @__mir_clo_argc\n"
            . '  store i64 ' . $fpi . ", ptr @__mir_clo_fp\n";
    }

    /**
     * The module's VARIADIC closures a dynamic invoke of `$argc` arguments may
     * reach with arguments FOR the pack — name => [capture count, fixed arity].
     * The indirect call hands such a closure its arguments positionally, the
     * first pack argument landing AS the pack; {@see emitDynClosurePaddedCall}
     * calls a match directly with the pack built. A closure with a by-ref
     * parameter keeps the indirect call.
     *
     * @return array<string, array{0: int, 1: int, 2: int}> [capture count, pack position, element code]
     */
    private function closurePackCandidates(int $argc): array
    {
        $out = [];
        foreach ($this->closureCaptures as $cname => $capCnt) {
            $k = $this->closurePackPos($cname, $capCnt);
            if ($k < 0 || $k >= $argc) { continue; }
            $out[$cname] = [$capCnt, $k, $this->closurePackElemCode($cname, $capCnt)];
        }
        return $out;
    }

    /** Pack element kinds a dynamic invoke can rebuild a cell pack into, by prefix code. */
    private const PACK_ELEM_KINDS = [1 => Type::KIND_STRING, 2 => Type::KIND_INT, 3 => Type::KIND_FLOAT, 4 => Type::KIND_BOOL];

    /**
     * The argument position of closure `$cname`'s variadic pack when a dynamic
     * invoke can build it — no by-ref parameter, an untyped or scalar-typed
     * element — or -1.
     */
    private function closurePackPos(string $cname, int $capCnt): int
    {
        $vars = $this->sigs->variadicParams[$cname] ?? [];
        $vi = -1;
        foreach ($vars as $i => $isVar) { if ($isVar) { $vi = (int)$i; } }
        $k = $vi - $capCnt;
        if ($vi < 0 || $k < 0) { return -1; }
        foreach ($this->sigs->refParams[$cname] ?? [] as $ri => $isRef) {
            if ($isRef && $ri >= $capCnt) { return -1; }
        }
        return $this->closurePackElemCode($cname, $capCnt) < 0 ? -1 : $k;
    }

    /** 0 untyped (cells), a {@see PACK_ELEM_KINDS} code, or -1 for an element a cell pack cannot become. */
    private function closurePackElemCode(string $cname, int $capCnt): int
    {
        $vi = -1;
        foreach ($this->sigs->variadicParams[$cname] ?? [] as $i => $isVar) { if ($isVar) { $vi = (int)$i; } }
        $pt = $this->sigs->paramTypes[$cname][$vi] ?? null;
        $el = $pt === null ? null : $pt->element;
        if ($el === null || $el->kind === Type::KIND_CELL || $el->kind === Type::KIND_UNKNOWN) { return 0; }
        foreach (self::PACK_ELEM_KINDS as $code => $kind) {
            if ($el->kind === $kind) { return (int)$code; }
        }
        return -1;
    }

    /**
     * A dynamic invoke of a closure whose prefix names an untyped variadic pack
     * at position k ({@see closureMetaPrefix}): the first k argument words go
     * positionally, the rest into the pack — cells, as the uniform ABI made
     * them. Branches to `$endL` with the result in `$res` on a match.
     *
     * @param string[] $argRegs
     */
    private function emitDynVariadicPackCalls(string $fpi, string $struct, array $argRegs, string $res, string $endL): string
    {
        /** @var array<int, bool> $ks pack position * 16 + element code */
        $ks = [];
        foreach ($this->closurePackCandidates(\count($argRegs)) as $ck) { $ks[$ck[1] * 16 + $ck[2]] = true; }
        if ($ks === []) { return ''; }
        // The pack position rides in the closure's prefix: a code pointer is no
        // identity across split parts, the prefix travels with every copy.
        $out = $this->closureMetaLoad($fpi, 0);
        $ok = $this->metaOk;
        // Bits 8-15 of a func-args closure hold its arity, no pack position.
        $faBit = $this->ssa->allocReg();
        $out .= '  ' . $faBit . ' = and i64 ' . $this->metaWord . ', ' . (string)self::CLOSURE_META_FUNC_ARGS . "\n";
        $noFa = $this->ssa->allocReg();
        $out .= '  ' . $noFa . ' = icmp eq i64 ' . $faBit . ", 0\n";
        $okPack = $this->ssa->allocReg();
        $out .= '  ' . $okPack . ' = and i1 ' . $ok . ', ' . $noFa . "\n";
        $ok = $okPack;
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = lshr i64 ' . $this->metaWord . ", 4\n";
        $vf = $this->ssa->allocReg();
        $out .= '  ' . $vf . ' = and i64 ' . $sh . ", 4095\n";
        foreach ($ks as $key => $_) {
            $k = \intdiv((int)$key, 16);
            $code = (int)$key % 16;
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $vf . ', ' . (string)(($k + 1) * 16 + $code) . "\n";
            $hit = $this->ssa->allocReg();
            $out .= '  ' . $hit . ' = and i1 ' . $ok . ', ' . $eq . "\n";
            $hitL = $this->ssa->allocLabel('cpack.hit');
            $nextL = $this->ssa->allocLabel('cpack.next');
            $out .= '  br i1 ' . $hit . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            $out .= $this->emitDynClosurePackCall($fpi, $k, $code, $struct, $argRegs);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        return $out;
    }

    private function packElemType(int $code): Type
    {
        if ($code === 1) { return Type::vec(Type::string_()); }
        if ($code === 2) { return Type::vec(Type::int_()); }
        if ($code === 3) { return Type::vec(Type::float_()); }
        return Type::vec(Type::bool_());
    }

    /** @param string[] $argRegs */
    private function emitDynClosurePackCall(string $fpi, int $k, int $code, string $struct, array $argRegs): string
    {
        $out = '';
        $elems = [];
        for ($i = $k; $i < \count($argRegs); $i = $i + 1) {
            $sn = '__cpack' . \substr($this->ssa->allocReg(), 2);
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . " = alloca i64\n";
            $out .= '  store i64 ' . $argRegs[$i] . ', ptr ' . $slot . "\n";
            $this->locals->slots[$sn] = $slot;
            $elems[] = new ArrayElement_(null, new \Compile\Mir\LoadLocal($sn, Type::cell()));
        }
        $out .= $this->emitNode(new ArrayLit($elems, Type::vec(Type::cell())));
        $out .= $this->coerceToI64();
        $pack = $this->lastValue;
        $flavor = 'veccell';
        if ($code > 0) {
            $pt = $this->packElemType($code);
            $src = $this->ssa->allocReg();
            $out .= '  ' . $src . ' = inttoptr i64 ' . $pack . " to ptr\n";
            $this->lastValue = $src;
            $this->lastValueType = 'ptr';
            $out .= $this->emitCellArrayToTyped($pt);
            $out .= $this->coerceToI64();
            $pack = $this->lastValue;
            $out .= '  call void @__mir_array_release_buf(ptr ' . $src . ")\n";
            $flavor = $this->discardReleaseFlavor($pt);
        }
        $argList = 'ptr ' . $struct;
        $argTypes = 'ptr';
        for ($i = 0; $i < $k; $i = $i + 1) { $argList .= ', i64 ' . $argRegs[$i]; $argTypes .= ', i64'; }
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = inttoptr i64 ' . $fpi . " to ptr\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 (' . $argTypes . ', i64) ' . $fp . '(' . $argList . ', i64 ' . $pack . ")\n";
        if ($flavor !== '') { $out .= $this->rcReleaseReg($pack, $flavor); }
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** @param string[] $argRegs */
    private function emitDynClosurePaddedCall(string $fpi, string $argList, string $argTypes, int $argc,
                                              string $struct = '', array $argRegs = []): string
    {
        $out = '';
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $endL = $this->ssa->allocLabel('cpad.end');
        if ($struct !== '' && \count($argRegs) === $argc) {
            $out .= $this->emitDynVariadicPackCalls($fpi, $struct, $argRegs, $res, $endL);
        }
        foreach ($this->closurePadCandidates($argc) as $cname => $capCnt) {
            $sym = '@manticore_' . $this->mangle($cname);
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $fpi . ', ptrtoint (ptr ' . $sym . " to i64)\n";
            $hitL = $this->ssa->allocLabel('cpad.hit');
            $nextL = $this->ssa->allocLabel('cpad.next');
            $out .= '  br i1 ' . $eq . ', label %' . $hitL . ', label %' . $nextL . "\n";
            $out .= $hitL . ":\n";
            $out .= $this->emitClosureDefaultPad($cname, $capCnt, $argc);
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 ' . $sym . '(' . $argList . $this->lastPadArgs . ")\n";
            $out .= $this->lastPadDrops;
            $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $nextL . ":\n";
        }
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = inttoptr i64 ' . $fpi . " to ptr\n";
        $out .= $this->cloArityStore($fpi, $argc);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 (' . $argTypes . ') ' . $fp . '(' . $argList . ")\n";
        $out .= '  store i64 ' . $r . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $v = $this->ssa->allocReg();
        $out .= '  ' . $v . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $v;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Does ANY closure in this module return by reference? The compile-time
     * gate on the runtime chain below — 0 means every invoke is emitted exactly
     * as it always was, so a program without `fn &()` pays nothing.
     */
    private function anyClosureReturnsByRef(): bool
    {
        foreach ($this->closureCaptures as $cname => $unused) {
            if ($this->sigs->returnsByRef[$cname] ?? false) { return true; }
        }
        return false;
    }

    /** Meta-word bit of a closure that reads func_get_args(). */
    private const CLOSURE_META_FUNC_ARGS = 2;

    /** Meta-word bit of php's FAKE closure: its identity hash sits at entry - 48 ({@see closureMetaPrefix}). */
    private const CLOSURE_META_FCC = 4;

    /** The declared arity of a closure whose surplus arguments a dynamic invoke hands over, or -1. */
    private function closureFuncArgsArity(string $cname, int $capCnt): int
    {
        if (!($this->sigs->usesFuncArgs[$cname] ?? false)) { return -1; }
        if (\in_array(true, $this->sigs->variadicParams[$cname] ?? [], true)) { return -1; }
        $arity = \count($this->sigs->paramTypes[$cname] ?? []) - $capCnt;
        return $arity >= 0 && $arity < 255 ? $arity : -1;
    }

    /**
     * A dynamic invoke writes more arguments than the callee declares: the closure ABI has no
     * operand for them, so a callee reading func_get_args() takes them off the overflow channel.
     * The callee is told by its prefix, a code pointer being no identity across split parts.
     *
     * @param string[] $argRegs the argument words, cells on the uniform closure ABI
     */
    private function emitDynFuncArgsSurplus(string $fpi, array $argRegs): string
    {
        $argc = \count($argRegs);
        /** @var array<int, bool> $ks */
        $ks = [];
        foreach ($this->closureCaptures as $cname => $capCnt) {
            $k = $this->closureFuncArgsArity($cname, $capCnt);
            if ($k >= 0 && $k < $argc) { $ks[$k] = true; }
        }
        if ($ks === []) { return ''; }
        $this->rt->needsFuncArgs = true;
        $out = $this->closureMetaLoad($fpi, 0);
        $ok = $this->metaOk;
        $low = $this->ssa->allocReg();
        $out .= '  ' . $low . ' = and i64 ' . $this->metaWord . ', ' . (string)(0xFF00 | self::CLOSURE_META_FUNC_ARGS) . "\n";
        foreach ($ks as $k => $_) {
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $low . ', ' . (string)((($k + 1) << 8) | self::CLOSURE_META_FUNC_ARGS) . "\n";
            $hit = $this->ssa->allocReg();
            $out .= '  ' . $hit . ' = and i1 ' . $ok . ', ' . $eq . "\n";
            $hitL = $this->ssa->allocLabel('cfa.hit');
            $nextL = $this->ssa->allocLabel('cfa.next');
            $out .= '  br i1 ' . $hit . ', label %' . $hitL . ', label %' . $nextL . "\n" . $hitL . ":\n";
            $elems = [];
            for ($i = (int)$k; $i < $argc; $i = $i + 1) {
                $sn = '__cfa' . \substr($this->ssa->allocReg(), 2);
                $slot = $this->ssa->allocReg();
                $out .= '  ' . $slot . " = alloca i64\n" . '  store i64 ' . $argRegs[$i] . ', ptr ' . $slot . "\n";
                $this->locals->slots[$sn] = $slot;
                $elems[] = new ArrayElement_(null, new \Compile\Mir\LoadLocal($sn, Type::cell()));
            }
            $out .= $this->emitNode(new ArrayLit($elems, Type::vec(Type::cell())));
            $out .= $this->coerceToI64();
            $out .= '  store i64 ' . $this->lastValue . ", ptr @__mir_fa_argx\n";
            $out .= '  br label %' . $nextL . "\n" . $nextL . ":\n";
        }
        return $out;
    }

    /** Tags the data word placed in front of a closure body that has a by-ref
     *  param or returns by reference. The low bit is "returns by reference". */
    private const CLOSURE_META_MAGIC = 0x4D434C4F52450000;
    /** Tags the two extra prefix words (row magic, row offset) of a reflected closure. */
    private const CLOSURE_ROW_MAGIC = 0x4D434C5257000000;

    /**
     * The `prefix` clause of closure `$cname`'s `define`: three words in front
     * of the entry point — tag, by-ref mask, raw-only by-ref mask. '' when the
     * closure has nothing to report (the reader treats that as all-by-value).
     *
     * The dynamic invoke recovers this from the fn pointer alone. A chain of
     * `icmp eq fp, @closure_N` could not: closures are `internal`, and a split
     * build gives every part its own copy of each, so a linkonce_odr prelude
     * body (`array_walk_recursive`) coalesced from one part compared against
     * an address no closure built in another part ever carried.
     */
    private function closureMetaPrefix(string $cname, int $capCnt, string $fccId = ''): string
    {
        $mask = $this->closureOwnRefMask($cname, $capCnt);
        $raw = $this->closureOwnRefMask($cname, $capCnt, true);
        $rr = ($this->sigs->returnsByRef[$cname] ?? false) ? 1 : 0;
        // Bits 8-15: 1 + the position of a variadic pack a dynamic invoke builds
        // from the trailing arguments, bits 4-7 its element code ({@see emitDynVariadicPackCalls}).
        $vk = $this->closurePackPos($cname, $capCnt);
        if ($vk >= 0 && $vk < 255) {
            $rr = $rr | (($vk + 1) << 8) | ($this->closurePackElemCode($cname, $capCnt) << 4);
        }
        // Bit 1 + bits 8-15: a closure reading func_get_args() and 1 + its declared arity, from
        // which a dynamic invoke knows what is surplus ({@see emitDynFuncArgsSurplus}).
        $faArity = $this->closureFuncArgsArity($cname, $capCnt);
        if ($faArity >= 0) { $rr = $rr | self::CLOSURE_META_FUNC_ARGS | (($faArity + 1) << 8); }
        if ($fccId !== '') {
            // php's FAKE closure: a sixth word, the identity hash, ahead of the
            // (possibly zero) row pair, flagged in the tag word. `__mir_obj_compare`
            // reads it off the code pointer — the code pointer itself is per
            // site and per split part, never an identity.
            $reflected = isset($this->reflClosureMeta[$cname]);
            return ' prefix [6 x i64] [i64 ' . (string)$this->fnvHash64($fccId)
                . ', i64 ' . ($reflected ? (string)self::CLOSURE_ROW_MAGIC : '0')
                . ', i64 ' . ($reflected
                    ? 'sub (i64 ptrtoint (ptr @__mc_fnmeta_' . $this->mangle($cname) . ' to i64), i64 ptrtoint (ptr @manticore_' . $this->mangle($cname) . ' to i64))'
                    : '0')
                . ', i64 ' . (string)(self::CLOSURE_META_MAGIC | $rr | self::CLOSURE_META_FCC)
                . ', i64 ' . (string)$mask . ', i64 ' . (string)$raw . ']';
        }
        if (isset($this->reflClosureMeta[$cname])) {
            // A reflected closure carries its metadata row in front of its entry:
            // the code pointer is no identity across split parts (each part has
            // its own copy of an internal closure), a prefix travels with every
            // copy. Two words ahead of the tag/mask/raw triple: row magic, then the
            // row address relative to the entry (an absolute one is a text relocation).
            return ' prefix [5 x i64] [i64 ' . (string)self::CLOSURE_ROW_MAGIC
                . ', i64 sub (i64 ptrtoint (ptr @__mc_fnmeta_' . $this->mangle($cname) . ' to i64), i64 ptrtoint (ptr @manticore_' . $this->mangle($cname) . ' to i64))'
                . ', i64 ' . (string)(self::CLOSURE_META_MAGIC | $rr)
                . ', i64 ' . (string)$mask . ', i64 ' . (string)$raw . ']';
        }
        if ($mask === 0 && $rr === 0) { return ''; }
        return ' prefix [3 x i64] [i64 ' . (string)(self::CLOSURE_META_MAGIC | $rr)
            . ', i64 ' . (string)$mask . ', i64 ' . (string)$raw . ']';
    }

    /** Registers set by {@see closureMetaLoad}: the word, and the tag-matches i1. */
    private string $metaWord = '';
    private string $metaOk = '';

    /**
     * Load meta word `$idx` (0 tag, 1 mask, 2 raw mask) of the closure at
     * `$fpReg`. Reading before the body is safe for any code pointer; the tag
     * check decides whether the word means anything.
     */

    private function closureMetaLoad(string $fpReg, int $idx): string
    {
        $out = '';
        $tagA = $this->ssa->allocReg();
        $out .= '  ' . $tagA . ' = sub i64 ' . $fpReg . ", 24\n";
        $tagP = $this->ssa->allocReg();
        $out .= '  ' . $tagP . ' = inttoptr i64 ' . $tagA . " to ptr\n";
        $tag = $this->ssa->allocReg();
        $out .= '  ' . $tag . ' = load i64, ptr ' . $tagP . "\n";
        $tagHi = $this->ssa->allocReg();
        $out .= '  ' . $tagHi . ' = and i64 ' . $tag . ", -65536\n";
        $ok = $this->ssa->allocReg();
        $out .= '  ' . $ok . ' = icmp eq i64 ' . $tagHi . ', ' . (string)self::CLOSURE_META_MAGIC . "\n";
        $this->metaOk = $ok;
        $this->metaWord = $tag;
        if ($idx === 0) { return $out; }
        $wa = $this->ssa->allocReg();
        $out .= '  ' . $wa . ' = sub i64 ' . $fpReg . ', ' . (string)(24 - 8 * $idx) . "\n";
        $wp = $this->ssa->allocReg();
        $out .= '  ' . $wp . ' = inttoptr i64 ' . $wa . " to ptr\n";
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = load i64, ptr ' . $wp . "\n";
        $this->metaWord = $w;
        return $out;
    }

    /**
     * i1 in `lastValue`: does the closure at `$fpReg` return by reference?
     * Reads the word {@see closureMetaPrefix} put in front of the body.
     */
    private function closureReturnsByRefChain(string $fpReg): string
    {
        $out = $this->closureMetaLoad($fpReg, 0);
        $bit = $this->ssa->allocReg();
        $out .= '  ' . $bit . ' = and i64 ' . $this->metaWord . ", 1\n";
        $nz = $this->ssa->allocReg();
        $out .= '  ' . $nz . ' = icmp ne i64 ' . $bit . ", 0\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = and i1 ' . $nz . ', ' . $this->metaOk . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i1';
        return $out;
    }

    /**
     * The by-ref union restricted to a call of `$argc` arguments — the
     * compile-time gate on the dynamic by-ref machinery. 0 means the module
     * declares no by-ref closure parameter this call could ever reach, and the
     * invoke is emitted exactly as it always was.
     */
    private function closureRefGate(int $argc): int
    {
        if ($argc <= 0) { return 0; }
        if ($argc > 62) { return $this->sigs->closureRefUnion; }
        return $this->sigs->closureRefUnion & ((1 << $argc) - 1);
    }

    /**
     * Recover a dynamic closure's by-ref mask from its fn ptr: the word
     * {@see closureMetaPrefix} placed in front of its body, behind a tag check
     * so a pointer that is not such a closure answers 0, i.e. today's
     * all-by-value behaviour. Leaves the mask in `lastValue`.
     */
    private function closureRefMaskChain(string $fpReg, bool $rawOnly = false): string
    {
        $out = $this->closureMetaLoad($fpReg, $rawOnly ? 2 : 1);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = select i1 ' . $this->metaOk . ', i64 ' . $this->metaWord . ", i64 0\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }
    /** Scratch out-params of {@see emitByRefCellUnboxArg} / {@see
     *  emitByRefCellBoxArg} (self-host has no list-destructure return;
     *  mirrors {@see EmitLlvm::$classIdReg}). */
    private string $refBoxSlot = '';
    private string $refBoxTmp = '';
    /** @var array<string, bool> scratch slot (SSA name) → holds a typed COPY of a cell array. */
    private array $byRefDecelled = [];


    /**
     * Box a concrete lvalue into a scratch slot and hand the callee that slot's
     * address; {@see emitByRefCellUnboxBack} translates it back afterwards.
     */
    private function emitByRefCellBoxArg(Node $a): string
    {
        $out = $this->byRefAddrOf($a);
        $slotAddr = $this->lastValue;
        $sp = $this->ssa->allocReg();
        $out .= '  ' . $sp . ' = inttoptr i64 ' . $slotAddr . " to ptr\n";
        $cv = $this->ssa->allocReg();
        $out .= '  ' . $cv . ' = load i64, ptr ' . $sp . "\n";
        $this->lastValue = $cv;
        $this->lastValueType = 'i64';
        $out .= $this->boxToCell($a->type);
        $tmp = $this->ssa->allocReg();
        $out .= '  ' . $tmp . " = alloca i64\n";
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $tmp . "\n";
        $taddr = $this->ssa->allocReg();
        $out .= '  ' . $taddr . ' = ptrtoint ptr ' . $tmp . " to i64\n";
        $this->refBoxSlot = $slotAddr;
        $this->refBoxTmp = $tmp;
        $this->lastValue = $taddr;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Unbox each scratch slot from {@see emitByRefCellBoxArg} back into the
     * caller's concrete slot. Read back, never assumed unchanged.
     *
     * @param string[] $slots
     * @param string[] $tmps
     * @param Type[]   $types
     */
    private function emitByRefCellUnboxBack(array $slots, array $tmps, array $types): string
    {
        $out = '';
        $bi = 0;
        foreach ($tmps as $tmp) {
            $t = $types[$bi];
            $rv = $this->ssa->allocReg();
            $out .= '  ' . $rv . ' = load i64, ptr ' . $tmp . "\n";
            $this->lastValue = $rv;
            $this->lastValueType = 'i64';
            if ($t->isArray()) {
                $out .= $this->emitCellArrayToTyped($t);
            } else {
                $this->intGuardOff = true;
                $out .= $this->unboxCellToType($t);
                $this->intGuardOff = false;
            }
            $out .= $this->coerceToI64();
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = inttoptr i64 ' . $slots[$bi] . " to ptr\n";
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $sp . "\n";
            $bi = $bi + 1;
        }
        return $out;
    }

    /**
     * A CELL lvalue bound to a RAW-payload by-ref parameter, for the METHOD /
     * STATIC / CTOR call paths — the free-function path has had this since the
     * `sort()`-through-a-mixed-slot fix, and the object paths never grew it.
     *
     * It is what a vivified out-variable needs: the fresh slot is a cell (only
     * a cell can carry both php's NULL and whatever the callee assigns), while
     * the callee's `?array &$out` parameter is erased and rides raw. Handing
     * over the cell slot directly makes the callee dereference the tag bits —
     * `$obj->fill(1, $undefined)` printed `float(6.36E-314)`.
     *
     * Leaves the scratch address in `lastValue` and the caller-slot / scratch
     * pair in {@see $refBoxSlot} / {@see $refBoxTmp} for the post-call rebox.
     */
    private function emitByRefCellUnboxArg(Node $a, ?Type $pt = null, string $errCtx = '', bool $nullOk = false): string
    {
        $out = '';
        // A user function's non-nullable scalar parameter refuses php's null, and a key the
        // address-taking below would VIVIFY is one: the test runs first, on a pure element read,
        // and raises once the key exists, as php does.
        $unset = '';
        if ($errCtx !== '' && !$nullOk && $pt !== null && ($this->isByRefScalarParam($pt) || $pt->kind === Type::KIND_STRING)
            && $this->isPureElementRead($a)) {
            $out .= $this->emitNode(new \Compile\Mir\Isset_([$a], Type::bool_()));
            $unset = $this->ssa->allocReg();
            $out .= '  ' . $unset . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
        }
        $dynMark = \count($this->dynBack);
        $out .= $this->byRefAddrOf($a);
        $dynIdx = \count($this->dynBack) > $dynMark ? \count($this->dynBack) - 1 : -1;
        if ($unset !== '') {
            $addr = $this->lastValue;
            $eb = $this->refElemBase;
            $out .= $this->emitThrowIf($unset, 'TypeError', $errCtx . 'must be of type ' . $pt->toString() . ', null given');
            $this->refElemBase = $eb;
            $this->lastValue = $addr;
            $this->lastValueType = 'i64';
        }
        $slotAddr = $this->lastValue;
        $sp = $this->ssa->allocReg();
        $out .= '  ' . $sp . ' = inttoptr i64 ' . $slotAddr . " to ptr\n";
        $cv = $this->ssa->allocReg();
        $out .= '  ' . $cv . ' = load i64, ptr ' . $sp . "\n";
        $elemBase = $this->refElemBase;
        $this->refElemBase = '';
        if ($elemBase !== '') {
            // An element of an ERASED array is encoded by the buffer's hint, not
            // necessarily a cell: decode it for the callee, encode it back after.
            $out .= $this->erasedBaseArray($elemBase);
            $dv = $this->ssa->allocReg();
            $out .= '  ' . $dv . ' = call i64 @__mir_elem_decode(ptr ' . $this->lastValue . ', i64 ' . $cv . ")\n";
            $cv = $dv;
        }
        if ($nullOk && $pt !== null && $pt->kind === Type::KIND_INT) {
            // the parameter takes a null (`int &$p = null`): as int 0 for the guard, every other type still refused
            $this->rt->needsTagged = true;
            $isNull = $this->ssa->allocReg();
            $out .= '  ' . $isNull . ' = icmp eq i64 ' . $cv . ', ' . (string)\Compile\MemoryAbi::CELL_NULL . "\n";
            $zero = $this->ssa->allocReg();
            $out .= '  ' . $zero . " = call i64 @__manticore_box_int(i64 0)\n";
            $nz = $this->ssa->allocReg();
            $out .= '  ' . $nz . ' = select i1 ' . $isNull . ', i64 ' . $zero . ', i64 ' . $cv . "\n";
            $cv = $nz;
        }
        $decelled = false;
        $scalar = $pt !== null && $this->isByRefScalarParam($pt);
        // A STRING param decodes too: php coerces the argument on entry, and the
        // bare payload of an int cell handed to `string &$s` was dereferenced
        // as a string pointer. The rendered string is the slot's own after the
        // re-box, as the callee's overwrite treats it.
        if ($scalar || ($pt !== null && $pt->kind === Type::KIND_STRING)) {
            // A SCALAR out-param (`preg_replace(…, int &$count)` handed a
            // `?int &$count`): the callee reads and writes the raw int, so
            // the scratch holds the decoded value, re-boxed by type after.
            $this->lastValue = $cv;
            $this->lastValueType = 'i64';
            // The cell's current value is a user function's INPUT when it names its own
            // parameter (`inc($m[2])` over `int &$n`: null is php's TypeError). Any other
            // callee's by-ref parameter is an out-parameter, and a null there is no argument.
            $this->intGuardOff = $errCtx === '';
            $this->unboxArgCtx = $errCtx;
            $out .= $this->unboxCellToType($pt);
            $this->unboxArgCtx = '';
            $this->intGuardOff = false;
            if ($this->lastValueType === 'double') {
                $bits = $this->ssa->allocReg();
                $out .= '  ' . $bits . ' = bitcast double ' . $this->lastValue . " to i64\n";
                $this->lastValue = $bits;
                $this->lastValueType = 'i64';
            }
            $out .= $this->coerceToI64();
            $raw = $this->lastValue;
        } else {
            $raw = $this->ssa->allocReg();
            $out .= '  ' . $raw . ' = and i64 ' . $cv . ", 281474976710655\n";
            // A cell array bound to a CONCRETE-element array param: the callee reads
            // raw words, but the buffer behind the cell is described by its OWN hint
            // (a cell-element container stores boxed elements). Hand it a typed copy
            // decoded by that hint; the rebox gives the slot's old buffer back.
            if ($elemBase === '' && $pt !== null && $this->needsDeCellify($pt, Type::vec(Type::cell()))) {
                $this->lastValue = $raw;
                $this->lastValueType = 'i64';
                $out .= $this->emitCellArrayToTyped($pt, true);
                $out .= $this->coerceToI64();
                $raw = $this->lastValue;
                $decelled = true;
            }
        }
        $tmp = $this->ssa->allocReg();
        $out .= '  ' . $tmp . " = alloca i64\n";
        $this->byRefDecelled[$tmp] = $decelled;
        // Written for EVERY scratch, scalar or not: the key is an SSA register
        // name, which the next function reuses. A stale scalar entry re-boxed
        // parse_str's nested array as an INT (`int(4387692744)`).
        // A STRING / OBJECT payload re-boxes by its own kind too: boxed as
        // `vec[cell]` a string came back as `array(24945)` and an object as an
        // array tag over the instance.
        $this->byRefScalarTmps[$tmp] = ($scalar || ($pt !== null && $this->isByRefPtrParam($pt))) ? $pt : null;
        $out .= '  store i64 ' . $raw . ', ptr ' . $tmp . "\n";
        $this->byRefElemBase[$tmp] = $elemBase;
        if ($dynIdx >= 0) {
            $this->dynBackTmps[$dynIdx] = $tmp;
            $out .= '  store i64 1, ptr ' . $this->dynBackConv[$dynIdx] . "\n";
        } else {
            $out .= $this->noteThrowBack($slotAddr, $tmp, null);
        }
        $taddr = $this->ssa->allocReg();
        $out .= '  ' . $taddr . ' = ptrtoint ptr ' . $tmp . " to i64\n";
        $this->refBoxSlot = $slotAddr;
        $this->refBoxTmp = $tmp;
        $this->lastValue = $taddr;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Re-box every scratch slot from {@see emitByRefCellUnboxArg} back into the
     * caller's cell slot after the call. The value is READ BACK, never assumed
     * unchanged — that is the whole point of a by-ref parameter. Boxed as
     * `vec[cell]` for the same reason the free-function path does: a concrete
     * element type would make `boxToCell` REBUILD the array and break the
     * aliasing the caller expects.
     *
     * @param string[] $slots
     * @param string[] $tmps
     */
    private function emitByRefCellRebox(array $slots, array $tmps): string
    {
        $out = '';
        $bi = 0;
        foreach ($tmps as $tmp) {
            $rv = $this->ssa->allocReg();
            $out .= '  ' . $rv . ' = load i64, ptr ' . $tmp . "\n";
            $this->lastValue = $rv;
            $this->lastValueType = 'i64';
            $st = $this->byRefScalarTmps[$tmp] ?? null;
            if ($st !== null) {
                if ($st->kind === Type::KIND_FLOAT) {
                    $d = $this->ssa->allocReg();
                    $out .= '  ' . $d . ' = bitcast i64 ' . $rv . " to double\n";
                    $this->lastValue = $d;
                    $this->lastValueType = 'double';
                }
                $out .= $this->boxToCell($st);
            } else {
                $out .= $this->boxToCell(Type::vec(Type::cell()));
            }
            $eb = $this->byRefElemBase[$tmp] ?? '';
            if ($eb !== '') {
                $bx = $this->lastValue;
                $out .= $this->erasedBaseArray($eb);
                $en = $this->ssa->allocReg();
                $out .= '  ' . $en . ' = call i64 @__mir_elem_encode(ptr ' . $this->lastValue . ', i64 ' . $bx . ")\n";
                $this->lastValue = $en;
            }
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = inttoptr i64 ' . $slots[$bi] . " to ptr\n";
            if ($this->byRefDecelled[$tmp] ?? false) {
                $old = $this->ssa->allocReg();
                $out .= '  ' . $old . ' = load i64, ptr ' . $sp . "\n";
                $out .= '  call void @__mir_cell_drop(i64 ' . $old . ")\n";
            }
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $sp . "\n";
            $bi = $bi + 1;
        }
        return $out;
    }

    /**
     * Can a runtime NAME reach `$fname`? Not an internal `__` helper, and not a
     * Monomorphize clone: `ksort$mono$p0_vec_cell` is no name php can spell, the
     * name `ksort` reaches the original, and every clone was one more inline arm.
     */
    /**
     * A builtin with no PHP-visible twin of its own is made callable by name through
     * `mctwin_<name>` (src/Runtime/Stdlib/BuiltinTwins.php). The twin is a distinct symbol, so a
     * direct call keeps the inline builtin and its inferred type, and only a call by runtime
     * name matches the public spelling.
     */
    private function dynfPublicName(string $fname): string
    {
        return \str_starts_with($fname, 'mctwin_') ? \substr($fname, 7) : $fname;
    }

    /** @var array<int, array<string, string>> argument count → the thunk symbol per table-reachable function */
    private array $dynfSymsMemo = [];
    /** @var array<string, Type> */
    private array $dynfNameableRt = [];
    private int $dynfNameableCount = -1;

    /**
     * The nameable functions of the signature table, in table order. A site walks them
     * per call: filtering 130k method names out each time was the emitter's quadratic.
     * @return array<string, Type>
     */
    private function dynfNameableSigs(): array
    {
        $n = \count($this->sigs->returnType);
        if ($n !== $this->dynfNameableCount) {
            $this->dynfNameableCount = $n;
            $this->dynfNameableRt = [];
            $this->dynfSymsMemo = [];
            foreach ($this->sigs->returnType as $fname => $rt) {
                if ($this->dynfNameable((string)$fname)) { $this->dynfNameableRt[(string)$fname] = $rt; }
            }
        }
        return $this->dynfNameableRt;
    }

    private function dynfNameable(string $fname): bool
    {
        return \strpos($fname, '__') === false && !\str_contains($fname, '$mono$');
    }

    /** Whether `$fname` ends in a variadic whose pack is an untyped / `mixed` array. */
    private function cellPackVariadic(string $fname): bool
    {
        $ptypes = $this->sigs->paramTypes[$fname] ?? [];
        $tot = \count($ptypes);
        if ($tot === 0 || !($this->sigs->variadicParams[$fname][$tot - 1] ?? false)) { return false; }
        // The twins' `mixed ...$values` reads back from the .sig as a pack of arrays; every one is a cell pack.
        if (\str_starts_with($fname, 'mctwin_')) { return true; }
        $el = $ptypes[$tot - 1]->element;
        return $el === null || $el->kind === Type::KIND_UNKNOWN || $el->kind === Type::KIND_CELL;
    }

    /** Does a call with `$argc` arguments fit `$fname`'s required..total range? */
    private function dynfArityFits(string $fname, int $argc): bool
    {
        $ptypes = $this->sigs->paramTypes[$fname] ?? [];
        $pdefs = $this->sigs->paramDefaults[$fname] ?? [];
        $tot = \count($ptypes);
        $vars = $this->sigs->variadicParams[$fname] ?? [];
        // A trailing variadic over a cell pack takes any surplus and may be empty: the thunk packs it.
        $tailVar = $this->cellPackVariadic($fname);
        if ($argc > $tot && !$tailVar && !isset($this->userFnNames[$fname])) { return false; }
        for ($pi = $argc; $pi < $tot; $pi = $pi + 1) {
            if (($pdefs[$pi] ?? null) === null && !($vars[$pi] ?? false)) { return false; }
        }
        return true;
    }

    private function isNameIntoCallable(?Type $pt, Node $a): bool
    {
        return $pt !== null && $pt->kind === Type::KIND_CLOSURE && $a->type->kind === Type::KIND_STRING;
    }

    /** Does `$fname` declare any parameter by reference? */
    private function anyRefParam(string $fname): bool
    {
        foreach ($this->sigs->refParams[$fname] ?? [] as $r) {
            if ($r) { return true; }
        }
        return false;
    }

    /** Union over the module's closures of {@see closureOwnRefMask} `$rawOnly`. */
    private function closureRawRefUnion(): int
    {
        if ($this->closureRawRefUnionMemo >= 0) { return $this->closureRawRefUnionMemo; }
        $u = 0;
        foreach ($this->closureCaptures as $cname => $capCnt) {
            $u = $u | $this->closureOwnRefMask($cname, $capCnt, true);
        }
        $this->closureRawRefUnionMemo = $u;
        return $u;
    }

    private int $closureRawRefUnionMemo = -1;

    /**
     * Bit `i` ⟺ closure `$cname`'s CALL slot `i` (params past the captures) is
     * by-ref. `$rawOnly` keeps only the by-ref slots whose param is NOT a cell —
     * the ones that read a raw payload through the reference
     * ({@see emitDynByRefArg}).
     */
    private function closureOwnRefMask(string $cname, int $capCnt, bool $rawOnly = false): int
    {
        $refs = $this->sigs->refParams[$cname] ?? [];
        $ptypes = $this->sigs->paramTypes[$cname] ?? [];
        $mask = 0;
        $slot = 0;
        $np = \count($refs);
        for ($pi = $capCnt; $pi < $np; $pi++) {
            $raw = !$rawOnly || ($ptypes[$pi] ?? null) === null || $ptypes[$pi]->kind !== Type::KIND_CELL;
            if ($refs[$pi] && $raw && $slot <= 62) { $mask = $mask | (1 << $slot); }
            $slot = $slot + 1;
        }
        return $mask;
    }

    /**
     * One argument at a call slot some closure declares by-ref, for a callee
     * only known at run time: the value operand and the address operand, joined
     * by a `select` on the mask bit.
     *
     * Only a SIDE-EFFECT-FREE address qualifies — a local's slot, or a property
     * GEP. `$a[$k]` is refused instead: taking an element's address VIVIFIES a
     * missing key, and doing that unconditionally would add a key php never
     * creates whenever the mask bit turns out to be 0. A named compile error is
     * the honest answer; a silently mutated array is not.
     *
     * @param array<int, array{0: string, 1: string}> $heldArgs [word, release flavor] of temporaries a refused send releases
     */
    private function emitDynByRefArg(Node $a, string $maskReg, int $pi, string $rawMask = '', string $fpReg = '', bool $sendValue = false, array $heldArgs = []): string
    {
        $this->dynRefDrop = '';
        $this->dynRefHeld = '';
        $this->dynRefSlot = '';
        $this->dynRefTmp = '';
        $this->dynRefBit = '';
        $this->dynRefUnbox = false;
        $out = $this->emitNode($a);
        // The by-value alternative is the SAME word every other dynamic call hands
        // over: an object / closure / array arg is boxed too, or a closure whose
        // param is a cell read the raw pointer as a float.
        $out .= $this->closureArgRepr($a->type, null, $a);
        $val = $this->lastValue;

        // a spilled temporary ({@see SpillFreshBases}) is a value, not the caller's variable
        $spill = $a->kind === Node::KIND_LOAD_LOCAL && \str_starts_with($a->name, '__fb_');
        $pure = (!$spill && $a->kind === Node::KIND_LOAD_LOCAL && isset($this->locals->slots[$a->name]))
            || ($a->kind === Node::KIND_LOAD_LOCAL && isset($this->locals->refLocals[$a->name]))
            // A module cell (a global, a superglobal, a `static`) is a slot like
            // a frame local's: its address is free and a CELL one takes the
            // scratch below, not the raw slot.
            || ($a->kind === Node::KIND_LOAD_LOCAL && isset($this->locals->globalBacked[$a->name]))
            || ($a->kind === Node::KIND_PROPERTY_ACCESS && $this->isByRefAddressable($a));
        if (!$pure) {
            if (!$spill && $this->isByRefAddressable($a)) {
                // `$a[$k]` at a slot some closure declares by-ref. Its address
                // can be taken, but not for free: `__mir_array_ref_slot`
                // VIVIFIES a missing key, so computing it unconditionally would
                // add an element php never creates whenever the runtime mask
                // turns out to be 0. Branch instead of `select` — the address
                // is then only materialised on the path that actually needs it.
                //
                // ⛔ Refusing at COMPILE time was tried and is the third time
                // that answer proved too broad: it stopped a whole tier-2 build
                // over a call whose callee takes nothing by reference.
                $slot = $this->ssa->allocReg();
                $out .= '  ' . $slot . " = alloca i64\n";
                $out .= $this->dynByRefBit($maskReg, $pi);
                $isRef = $this->lastIsRef;
                $refL = $this->ssa->allocLabel('dynref.take');
                $valL = $this->ssa->allocLabel('dynref.val');
                $joinL = $this->ssa->allocLabel('dynref.join');
                $out .= '  br i1 ' . $isRef . ', label %' . $refL . ', label %' . $valL . "\n";
                $out .= $refL . ":\n";
                $out .= $this->byRefAddrOf($a);
                $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
                $out .= '  br label %' . $joinL . "\n";
                $out .= $valL . ":\n";
                $out .= '  store i64 ' . $val . ', ptr ' . $slot . "\n";
                $out .= '  br label %' . $joinL . "\n";
                $out .= $joinL . ":\n";
                $op = $this->ssa->allocReg();
                $out .= '  ' . $op . ' = load i64, ptr ' . $slot . "\n";
                $this->lastValue = $op;
                $this->lastValueType = 'i64';
                return $out;
            }
            // Not an lvalue. The scratch owns a count of the value: the callee's write releases the old one, so
            // whatever is in it after the call is given back. A call result passes as that copy (php: a Notice);
            // anything else is php's Error when the callee takes it by reference.
            $owned = $this->closureArgOwnsBox($a->type, null) || $this->freshRcArgFlavor($a) !== '' || $this->isFreshStringTemp($a);
            if ($sendValue) {
                $out .= $this->emitDynSendValueError($maskReg, $fpReg, $pi, $owned ? \array_merge($heldArgs, [[$val, 'cell']]) : $heldArgs);
            }
            if (!$owned) {
                $this->rt->needsTagged = true;
                $out .= '  call void @__mir_cell_retain(i64 ' . $val . ")\n";
            }
            $tmp = $this->ssa->allocReg();
            $out .= '  ' . $tmp . " = alloca i64\n";
            $out .= '  store i64 ' . $val . ', ptr ' . $tmp . "\n";
            $left = $this->ssa->allocReg();
            $this->dynRefDrop = '  ' . $left . ' = load i64, ptr ' . $tmp . "\n"
                . '  call void @__mir_cell_drop(i64 ' . $left . ")\n";
            $this->dynRefHeld = $val;
            $addrT = $this->ssa->allocReg();
            $out .= '  ' . $addrT . ' = ptrtoint ptr ' . $tmp . " to i64\n";
            $out .= $this->dynByRefSelect($maskReg, $pi, $addrT, $val);
            return $out;
        }
        $out .= $this->byRefAddrOf($a);
        $addr = $this->lastValue;
        // A CELL lvalue goes over as-is to a CELL by-ref param — that closure
        // reads and writes the slot as a cell. Only a closure whose by-ref
        // param is TYPED reads a raw payload through it: for that one the same
        // scratch-and-rebox contract the static paths use, decided by a second
        // RUNTIME bit ({@see closureOwnRefMask} `$rawOnly`), so the write-back
        // is a `select` too, leaving the caller's slot untouched otherwise.
        if ($a->type->kind === Type::KIND_CELL && $rawMask === '') {
            return $out . $this->dynByRefSelect($maskReg, $pi, $addr, $val);
        }
        if ($a->type->kind === Type::KIND_CELL) {
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = inttoptr i64 ' . $addr . " to ptr\n";
            $cv = $this->ssa->allocReg();
            $out .= '  ' . $cv . ' = load i64, ptr ' . $sp . "\n";
            $raw = $this->ssa->allocReg();
            $out .= '  ' . $raw . ' = and i64 ' . $cv . ", 281474976710655\n";
            $tmp = $this->ssa->allocReg();
            $out .= '  ' . $tmp . " = alloca i64\n";
            $out .= '  store i64 ' . $raw . ', ptr ' . $tmp . "\n";
            $taddr = $this->ssa->allocReg();
            $out .= '  ' . $taddr . ' = ptrtoint ptr ' . $tmp . " to i64\n";
            $out .= $this->dynByRefBit($rawMask, $pi);
            $isRaw = $this->lastIsRef;
            $refAddr = $this->ssa->allocReg();
            $out .= '  ' . $refAddr . ' = select i1 ' . $isRaw . ', i64 ' . $taddr . ', i64 ' . $addr . "\n";
            $out .= $this->dynByRefSelect($maskReg, $pi, $refAddr, $val);
            $op = $this->lastValue;
            $both = $this->ssa->allocReg();
            $out .= '  ' . $both . ' = and i1 ' . $this->lastIsRef . ', ' . $isRaw . "\n";
            $this->dynRefSlot = $addr;
            $this->dynRefTmp = $tmp;
            $this->dynRefBit = $both;
            $this->lastValue = $op;
            $this->lastValueType = 'i64';
            return $out;
        }
        // A concrete cell-element array (`vec[cell]` / `assoc[*,cell]`) handed to a closure whose by-ref param is
        // an UNTYPED cell: the callee reads and writes a cell slot, so it gets a scratch cell holding the array,
        // and the call's tail unboxes whatever array it left there back into the typed slot. A callee that
        // wrote a non-array fails there by name instead of leaving a scalar behind a typed slot.
        $ae = $a->type->element;
        if (($a->type->isVec() || $a->type->isAssoc()) && $ae !== null && $ae->kind === Type::KIND_CELL) {
            $this->rt->needsTagged = true;
            $sp0 = $this->ssa->allocReg();
            $out .= '  ' . $sp0 . ' = inttoptr i64 ' . $addr . " to ptr\n";
            $cur0 = $this->ssa->allocReg();
            $out .= '  ' . $cur0 . ' = load i64, ptr ' . $sp0 . "\n";
            $bp = $this->ssa->allocReg();
            $out .= '  ' . $bp . ' = inttoptr i64 ' . $cur0 . " to ptr\n";
            $bx = $this->ssa->allocReg();
            $out .= '  ' . $bx . ' = call i64 @__manticore_box_array(ptr ' . $bp . ")\n";
            $tmp = $this->ssa->allocReg();
            $out .= '  ' . $tmp . " = alloca i64\n";
            $out .= '  store i64 ' . $bx . ', ptr ' . $tmp . "\n";
            $taddr = $this->ssa->allocReg();
            $out .= '  ' . $taddr . ' = ptrtoint ptr ' . $tmp . " to i64\n";
            $out .= $this->dynByRefBit($maskReg, $pi);
            $anyRef = $this->lastIsRef;
            $isRaw = 'false';
            if ($rawMask !== '') {
                // A closure whose by-ref param is TYPED still reads a raw payload through the slot.
                $out .= $this->dynByRefTypedGuard($rawMask, $pi, $a->type);
                $out .= $this->dynByRefBit($rawMask, $pi);
                $isRaw = $this->lastIsRef;
            }
            $refAddr = $this->ssa->allocReg();
            $out .= '  ' . $refAddr . ' = select i1 ' . $isRaw . ', i64 ' . $addr . ', i64 ' . $taddr . "\n";
            $out .= $this->dynByRefSelect($maskReg, $pi, $refAddr, $val);
            $op = $this->lastValue;
            $this->dynRefSlot = $addr;
            $this->dynRefTmp = $tmp;
            $this->dynRefBit = $anyRef;
            $this->dynRefUnbox = true;
            $this->lastValue = $op;
            $this->lastValueType = 'i64';
            return $out;
        }
        // A CONCRETE lvalue cannot receive what a dynamic callee writes: the
        // callee may replace the array wholesale — `$pre = ['stale']` handed to
        // `fn (&$out) => $out = [1, 2]` leaves ints in a slot still typed
        // `vec[string]`, and the next read walks them as pointers.
        //
        // Refusing at COMPILE time was tried and is far too broad: the union
        // only says "some closure declares slot $pi by-ref", so an unrelated
        // `array_diff_ukey($a, $b, 'strcasecmp')` comparator was rejected. Trap
        // on the runtime bit instead — it fires only when THIS callee really
        // does take the argument by reference, and it fires BEFORE the call, so
        // nothing has happened yet.
        $out .= $this->dynByRefTypedGuard($maskReg, $pi, $a->type);
        $this->lastValue = $val;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * php's `Error` for a by-value expression reaching a by-reference parameter of the closure run-time `$fpReg` names,
     * raised when the mask says so. The parameter's name comes from the closure the pointer matches.
     *
     * @param array<int, array{0: string, 1: string}> $held
     */
    private function emitDynSendValueError(string $maskReg, string $fpReg, int $pi, array $held): string
    {
        $out = $this->dynByRefBit($maskReg, $pi);
        $bit = $this->lastIsRef;
        /** @var array<string, string> $names closure → its parameter's name */
        $names = [];
        foreach ($this->closureCaptures as $cname => $capCnt) {
            if (($this->closureOwnRefMask($cname, $capCnt) & (1 << $pi)) !== 0) {
                $names[$cname] = (string)($this->sigs->paramNames[$cname][$capCnt + $pi] ?? '');
            }
        }
        $msg = static fn (string $p): string => '{closure}(): Argument #' . (string)($pi + 1)
            . ($p === '' ? '' : ' ($' . $p . ')') . ' could not be passed by reference';
        $fail = $this->ssa->allocLabel('sendval.throw');
        $ok = $this->ssa->allocLabel('sendval.ok');
        $out .= '  br i1 ' . $bit . ', label %' . $fail . ', label %' . $ok . "\n" . $fail . ":\n" . $this->releaseHeldArgs($held);
        $first = (string)(\reset($names) ?: '');
        if ($fpReg !== '' && \count(\array_unique($names)) > 1) {
            foreach ($names as $cname => $p) {
                if ($p === $first) { continue; }
                $is = $this->ssa->allocReg();
                $out .= '  ' . $is . ' = icmp eq i64 ' . $fpReg . ', ptrtoint (ptr @manticore_' . $this->mangle($cname) . " to i64)\n";
                $out .= $this->emitThrowIf($is, 'Error', $msg($p));
            }
        }
        $out .= $this->emitThrowIf('true', 'Error', $msg($first));
        return $out . '  br label %' . $ok . "\n" . $ok . ":\n";
    }

    /** @param array<int, array{0: string, 1: string}> $held [word, release flavor] */
    private function releaseHeldArgs(array $held): string
    {
        $out = '';
        foreach ($held as [$word, $flavor]) { $out .= $this->rcReleaseReg($word, $flavor); }
        return $out;
    }

    /** Named fatal when the runtime mask binds `$pi` by reference but the
     *  caller's variable is concretely typed. {@see emitDynByRefArg} */
    private function dynByRefTypedGuard(string $maskReg, int $pi, Type $t): string
    {
        $sh = $this->ssa->allocReg();
        $out = '  ' . $sh . ' = lshr i64 ' . $maskReg . ', ' . (string)$pi . "\n";
        $bit = $this->ssa->allocReg();
        $out .= '  ' . $bit . ' = and i64 ' . $sh . ", 1\n";
        $isRef = $this->ssa->allocReg();
        $out .= '  ' . $isRef . ' = icmp ne i64 ' . $bit . ", 0\n";
        $trapL = $this->ssa->allocLabel('dynref.typed');
        $okL = $this->ssa->allocLabel('dynref.ok');
        $out .= '  br i1 ' . $isRef . ', label %' . $trapL . ', label %' . $okL . "\n";
        $out .= $trapL . ":\n";
        $out .= $this->emitNamedFatal('PHP Fatal error:  cannot bind argument '
            . (string)($pi + 1) . ' of a dynamic closure call by reference: the variable is typed '
            . $t->toString() . '; initialise it to null first');
        $out .= '  br label %' . $okL . "\n";
        $out .= $okL . ":\n";
        return $out;
    }

    /**
     * An argument for a dynamic call that passes BY VALUE but may reach a
     * by-ref parameter — `Closure::call($obj, …)`, whose own signature is
     * `mixed ...$args`, so php copies before forwarding and merely warns
     * "must be passed by reference, value given".
     *
     * The callee still DEREFERENCES such a parameter unconditionally, so a
     * plain value crashes it. Back the value with a throwaway slot and select
     * its address when the runtime mask says by-ref: the callee's write lands
     * in the temporary and is discarded, which is exactly php's outcome.
     */
    private function emitDynByRefValueArg(Node $a, string $maskReg, int $pi): string
    {
        $out = $this->emitNode($a);
        if ($this->isCellBoxableArg($a->type)) {
            $out .= $this->boxToCell($a->type);
        } else {
            $out .= $this->coerceToI64();
        }
        $val = $this->lastValue;
        $tmp = $this->ssa->allocReg();
        $out .= '  ' . $tmp . " = alloca i64\n";
        $out .= '  store i64 ' . $val . ', ptr ' . $tmp . "\n";
        $addr = $this->ssa->allocReg();
        $out .= '  ' . $addr . ' = ptrtoint ptr ' . $tmp . " to i64\n";
        return $out . $this->dynByRefSelect($maskReg, $pi, $addr, $val);
    }

    /** Scratch out-params of {@see emitDynByRefArg} ('' when no rebox is due). */
    private string $dynRefSlot = '';
    private string $dynRefTmp = '';
    private string $dynRefBit = '';
    /** The scratch holds a CELL the post-call step unboxes into a concrete array slot ({@see emitDynByRefRebox}). */
    private bool $dynRefUnbox = false;
    /** IR that releases what a by-value argument's scratch holds after the call ('' = none). */
    private string $dynRefDrop = '';
    /** The scratch's word, owned until the call returns ('' = none). */
    private string $dynRefHeld = '';
    /** The `%isref` predicate {@see dynByRefSelect} just produced. */
    private string $lastIsRef = '';

    /**
     * Re-box each cell lvalue the dynamic by-ref path spilled, but only where
     * the runtime mask actually said by-reference — a `select` against the
     * slot's current value, so a by-VALUE slot is written back unchanged.
     *
     * @param string[] $slots
     * @param string[] $tmps
     * @param string[] $bits
     * @param bool[] $unbox
     */
    private function emitDynByRefRebox(array $slots, array $tmps, array $bits, array $unbox = []): string
    {
        $out = '';
        $bi = 0;
        foreach ($tmps as $tmp) {
            $rv = $this->ssa->allocReg();
            $out .= '  ' . $rv . ' = load i64, ptr ' . $tmp . "\n";
            if ($unbox[$bi] ?? false) {
                $out .= $this->emitDynByRefUnbox($slots[$bi], $rv, $bits[$bi]);
                $bi = $bi + 1;
                continue;
            }
            $this->lastValue = $rv;
            $this->lastValueType = 'i64';
            $out .= $this->boxToCell(Type::vec(Type::cell()));
            $boxed = $this->lastValue;
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = inttoptr i64 ' . $slots[$bi] . " to ptr\n";
            $cur = $this->ssa->allocReg();
            $out .= '  ' . $cur . ' = load i64, ptr ' . $sp . "\n";
            $pick = $this->ssa->allocReg();
            $out .= '  ' . $pick . ' = select i1 ' . $bits[$bi] . ', i64 ' . $boxed
                  . ', i64 ' . $cur . "\n";
            $out .= '  store i64 ' . $pick . ', ptr ' . $sp . "\n";
            $bi = $bi + 1;
        }
        return $out;
    }

    /**
     * The tail of the scratch-cell arm in {@see emitDynByRefArg}: when the closure took the scratch
     * (`$bit`), what it left there must still be an ARRAY cell, and its payload becomes the typed slot's value.
     */
    private function emitDynByRefUnbox(string $slotAddr, string $cell, string $bit): string
    {
        $hd = $this->ssa->allocReg();
        $out = '  ' . $hd . ' = and i64 ' . $cell . ', -281474976710656' . "\n";
        $isArr = $this->ssa->allocReg();
        $out .= '  ' . $isArr . ' = icmp eq i64 ' . $hd . ', ' . (string)\Compile\MemoryAbi::CELL_ARRAY_TAG_BITS . "\n";
        $bad = $this->ssa->allocReg();
        $out .= '  ' . $bad . ' = xor i1 ' . $isArr . ", true\n";
        $trap = $this->ssa->allocReg();
        $out .= '  ' . $trap . ' = and i1 ' . $bit . ', ' . $bad . "\n";
        $trapL = $this->ssa->allocLabel('dynunbox.bad');
        $okL = $this->ssa->allocLabel('dynunbox.ok');
        $out .= '  br i1 ' . $trap . ', label %' . $trapL . ', label %' . $okL . "\n";
        $out .= $trapL . ":\n";
        $out .= $this->emitNamedFatal('PHP Fatal error:  a by-reference closure parameter replaced an array variable with a non-array value');
        $out .= '  br label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $pay = $this->ssa->allocReg();
        $out .= '  ' . $pay . ' = and i64 ' . $cell . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $sp = $this->ssa->allocReg();
        $out .= '  ' . $sp . ' = inttoptr i64 ' . $slotAddr . " to ptr\n";
        $cur = $this->ssa->allocReg();
        $out .= '  ' . $cur . ' = load i64, ptr ' . $sp . "\n";
        $pick = $this->ssa->allocReg();
        $out .= '  ' . $pick . ' = select i1 ' . $bit . ', i64 ' . $pay . ', i64 ' . $cur . "\n";
        $out .= '  store i64 ' . $pick . ', ptr ' . $sp . "\n";
        return $out;
    }
    /** `(mask >> $pi) & 1 != 0` — leaves the predicate in {@see $lastIsRef}. */
    private function dynByRefBit(string $maskReg, int $pi): string
    {
        $sh = $this->ssa->allocReg();
        $out = '  ' . $sh . ' = lshr i64 ' . $maskReg . ', ' . (string)$pi . "\n";
        $bit = $this->ssa->allocReg();
        $out .= '  ' . $bit . ' = and i64 ' . $sh . ", 1\n";
        $isRef = $this->ssa->allocReg();
        $out .= '  ' . $isRef . ' = icmp ne i64 ' . $bit . ", 0\n";
        $this->lastIsRef = $isRef;
        return $out;
    }

    /** `select (mask >> $pi) & 1, $addr, $val` — leaves the operand in lastValue. */
    private function dynByRefSelect(string $maskReg, int $pi, string $addr, string $val): string
    {
        $out = $this->dynByRefBit($maskReg, $pi);
        $isRef = $this->lastIsRef;
        $op = $this->ssa->allocReg();
        $out .= '  ' . $op . ' = select i1 ' . $isRef . ', i64 ' . $addr . ', i64 ' . $val . "\n";
        $this->lastIsRef = $isRef;
        $this->lastValue = $op;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `$cb(...$arr)` where `$cb` is a DYNAMIC closure of unknown arity. The
     * closure struct carries no arity and an indirect call's signature is fixed
     * per call site, so we can't emit one variable-length call. Instead switch
     * on the runtime arg count (numFixed + array length) and, for each count K,
     * emit a fixed K-arg indirect call — so when the runtime count matches the
     * closure's real arity (the correct-args case) the signature matches
     * exactly, no UB. Counts beyond MAX_DYN_SPREAD_ARITY fall through to a
     * zero result. Each scalar arg is boxed to a tagged cell (uniform closure
     * ABI), the same as the static-arity path.
     * @param Node[] $args
     */
    private function emitDynClosureSpread(string $struct, array $args, int $spreadPos, Type $retType): string
    {
        if ($spreadPos !== \count($args) - 1) {
            $shape = [];
            $line = 0;
            foreach ($args as $a) {
                $shape[] = $a->kind === Node::KIND_SPREAD ? '...' : '_';
                if ($line === 0) { $line = $a->line; }
            }
            throw new \RuntimeException('only a single trailing spread into a dynamic closure is supported (args '
                . \implode(',', $shape) . ', line ' . (string)$line . ')');
        }
        // A spread builds each arity arm's argument list directly, so the
        // by-ref `select` the fixed-arity path uses has nowhere to go — and the
        // arity a slot lands on is itself a runtime value, so the mask cannot
        // even be indexed. Refuse AT RUN TIME if the callee turns out to declare
        // a by-ref parameter; silently passing its value would drop the write.
        // Gated on the union, so a program without one pays nothing.
        if ($this->sigs->closureRefUnion !== 0) {
            $out = $this->emitDynSpreadRefGuard($struct);
            return $out . $this->emitDynClosureSpreadBody($struct, $args, $spreadPos, $retType);
        }
        return $this->emitDynClosureSpreadBody($struct, $args, $spreadPos, $retType);
    }

    /**
     * Trap if the dynamic closure about to receive a spread declares any by-ref
     * parameter. A named fatal beats a lost mutation.
     */
    private function emitDynSpreadRefGuard(string $struct): string
    {
        $fp = $this->ssa->allocReg();
        $out = '  ' . $fp . ' = load i64, ptr ' . $struct . "\n";
        $out .= $this->closureRefMaskChain($fp);
        $mask = $this->lastValue;
        $bad = $this->ssa->allocReg();
        $out .= '  ' . $bad . ' = icmp ne i64 ' . $mask . ", 0\n";
        $trapL = $this->ssa->allocLabel('dynspread.byref');
        $okL = $this->ssa->allocLabel('dynspread.ok');
        $out .= '  br i1 ' . $bad . ', label %' . $trapL . ', label %' . $okL . "\n";
        $out .= $trapL . ":\n";
        $out .= $this->emitNamedFatal(
            'PHP Fatal error:  by-ref parameter through a spread into a dynamic closure is unsupported');
        $out .= '  br label %' . $okL . "\n";
        $out .= $okL . ":\n";
        return $out;
    }

    /**
     * Write `$msg` to stderr and exit 255. The message goes through the string
     * pool (its data pointer is NUL-terminated for exactly this kind of libc
     * interop) and doubles as the `dprintf` format — it carries no `%`.
     */
    private function emitNamedFatal(string $msg): string
    {
        $this->libcExtra['dprintf'] = 'declare i32 @dprintf(i32, ptr, ...)';
        $this->libcExtra['exit'] = 'declare void @exit(i32)';
        $id = $this->pool->intern($msg . "\n");
        $out = '  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr ' . $this->strLitId($id) . ")\n";
        $out .= "  call void @exit(i32 255)\n";
        return $out;
    }

    /** @param Node[] $args */
    private function emitDynClosureSpreadBody(string $struct, array $args, int $spreadPos, Type $retType): string
    {
        $maxArity = 10;
        $numFixed = $spreadPos;
        $out = '';
        $fixedRegs = [];
        for ($i = 0; $i < $numFixed; $i = $i + 1) {
            $out .= $this->emitNode($args[$i]);
            if ($this->isCellBoxableArg($args[$i]->type)) {
                $out .= $this->boxToCell($args[$i]->type);
            } else {
                $out .= $this->coerceToI64();
            }
            $fixedRegs[] = $this->lastValue;
        }
        $out .= $this->emitSpreadOperand($args[$spreadPos]->operand);
        $arr = $this->lastValue;
        $elemType = $args[$spreadPos]->operand->type->element ?? null;
        $boxElem = $elemType !== null && $elemType->kind !== Type::KIND_CELL
            && $elemType->kind !== Type::KIND_UNKNOWN
            && $this->isCellBoxableArg($elemType);
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = call i64 @__mir_array_live_len(ptr ' . $arr . ")\n";
        $total = $this->ssa->allocReg();
        $out .= '  ' . $total . ' = add i64 ' . $len . ', ' . (string)$numFixed . "\n";
        $fpi = $this->ssa->allocReg();
        $out .= '  ' . $fpi . ' = load i64, ptr ' . $struct . "\n";
        $fp = $this->ssa->allocReg();
        $out .= '  ' . $fp . ' = inttoptr i64 ' . $fpi . " to ptr\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $res . "\n";
        $endL = $this->ssa->allocLabel('clspread.end');
        $defL = $this->ssa->allocLabel('clspread.def');
        $caseL = [];
        for ($k = $numFixed; $k <= $maxArity; $k = $k + 1) {
            $caseL[$k] = $this->ssa->allocLabel('clspread.c' . $k);
        }
        $sw = '  switch i64 ' . $total . ', label %' . $defL . " [\n";
        for ($k = $numFixed; $k <= $maxArity; $k = $k + 1) {
            $sw .= '    i64 ' . $k . ', label %' . $caseL[$k] . "\n";
        }
        $out .= $sw . "  ]\n";
        for ($k = $numFixed; $k <= $maxArity; $k = $k + 1) {
            $out .= $caseL[$k] . ":\n";
            $argList = 'ptr ' . $struct;
            $argTypes = 'ptr';
            $armRegs = [];
            for ($f = 0; $f < $numFixed; $f = $f + 1) {
                $argList .= ', i64 ' . $fixedRegs[$f];
                $argTypes .= ', i64';
                $armRegs[] = $fixedRegs[$f];
            }
            for ($e = 0; $e < $k - $numFixed; $e = $e + 1) {
                $ev = $this->ssa->allocReg();
                $out .= '  ' . $ev . ' = call i64 @__mir_array_value_at(ptr ' . $arr
                      . ', i64 ' . (string)$e . ")\n";
                if ($boxElem) {
                    $this->lastValue = $ev;
                    $this->lastValueType = 'i64';
                    $out .= $this->boxToCell($elemType);
                    $ev = $this->lastValue;
                }
                $argList .= ', i64 ' . $ev;
                $argTypes .= ', i64';
                $armRegs[] = $ev;
            }
            // A variadic closure takes its trailing arguments as ONE pack, not positionally.
            $out .= $this->emitDynVariadicPackCalls($fpi, $struct, $armRegs, $res, $endL);
            // The arity pair, so a parameter this arm leaves out takes its default.
            $out .= $this->cloArityStore($fpi, $k);
            $rk = $this->ssa->allocReg();
            $out .= '  ' . $rk . ' = call i64 (' . $argTypes . ') ' . $fp . '(' . $argList . ")\n";
            $out .= '  store i64 ' . $rk . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $endL . "\n";
        }
        $out .= $defL . ":\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $rres = $this->ssa->allocReg();
        $out .= '  ' . $rres . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $rres;
        $this->lastValueType = 'i64';
        if ($this->isCellScalarParam($retType)) {
            $out .= $this->unboxCellToType($retType);
        }
        if ($retType->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }

    /**
     * A bare method / static-call statement discards its return value.
     * Under the +1 owned-return convention an rc-managed result leaks
     * unless released here — this is the caller-side half of the
     * convention (the stored-result path releases at scope exit).
     * Free-function calls are excluded: builtins don't uniformly own
     * their result (some return borrowed elements), so releasing them
     * could over-release. User methods / static calls always +1.
     */
    /**
     * The `ARRAY_ELEM_HINT_*` code a by-ref array lvalue must be conformed to
     * after the call, or null when nothing can have changed its element repr:
     * the caller's array has a CONCRETE element kind with a hint code, and the
     * callee's param declares an erased or cell element (a bare `array &`, a
     * `mixed[] &`), so its writes are what the callee's channel makes them.
     * A callee that declares the same concrete element writes raw words already.
     * @param Type[] $ptypes
     */
    private function byRefConformKind(Node $a, array $ptypes, int $ai): ?int
    {
        $t = $a->type;
        if (!$t->isVec() && !$t->isAssoc()) { return null; }
        $el = $t->element;
        if ($el === null) { return null; }
        $code = $this->elementHintCodeForType($el);
        if ($code === null || $code === \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) { return null; }
        $pt = $ptypes[$ai] ?? null;
        if ($pt === null) { return $code; }
        if ($pt->kind === Type::KIND_CELL || $pt->kind === Type::KIND_UNKNOWN) { return $code; }
        if (!$pt->isArray()) { return null; }
        $pel = $pt->element;
        if ($pel === null || $pel->kind === Type::KIND_CELL || $pel->kind === Type::KIND_UNKNOWN) { return $code; }
        return null;
    }

    /**
     * Whether a by-ref arg is a CELL being handed to a param that expects a raw
     * payload — the case that needs an unbox/re-box around the call.
     *
     * The by-VALUE path unboxes (see unboxCellArg), but a by-ref arg passes the
     * slot ADDRESS, so the callee reads the caller's NaN-boxed bits as a raw
     * pointer and faults: `$a = file($p); sort($a);` (file returns
     * `string[]|false` ⇒ a cell) dereferenced the tag.
     *
     * An erased param (KIND_UNKNOWN — what a bare `array` hint lowers to, see
     * LowerTypes) counts: erased still means a RAW array at runtime, the
     * elements being cells. Gating on KIND_CELL alone would let exactly these
     * fall through.
     * @param Type[] $ptypes
     */
    private function byRefNeedsCellUnbox(Node $a, array $ptypes, int $ai): bool
    {
        if ($a->type->kind !== Type::KIND_CELL && !$this->isBoxedViewArg($a)) { return false; }
        $pt = $ptypes[$ai] ?? null;
        if ($pt === null) { return false; }
        $pk = $pt->kind;
        return $pk === Type::KIND_UNKNOWN || $pk === Type::KIND_ARRAY
            || $this->isByRefPtrParam($pt) || $this->isByRefScalarParam($pt);
    }

    /** `$local[<const or local>]`: reading it twice has no side effect. */
    private function isPureElementRead(Node $a): bool
    {
        if ($a->kind !== Node::KIND_ARRAY_ACCESS || $a->array->kind !== Node::KIND_LOAD_LOCAL) { return false; }
        $k = $a->index->kind;
        return $k === Node::KIND_INT_CONST || $k === Node::KIND_STRING_CONST || $k === Node::KIND_LOAD_LOCAL;
    }

    /** A raw string / object-pointer by-ref param: re-boxed by its own kind. */
    private function isByRefPtrParam(Type $pt): bool
    {
        return $pt->kind === Type::KIND_STRING
            || ($pt->kind === Type::KIND_OBJ && !$this->isEnumType($pt));
    }

    /** @var array<string, string> scratch alloca → caller slot of its erased array base ('' = plain cell element) */
    private array $byRefElemBase = [];

    /** IR leaving the raw array pointer held by an erased base's slot in lastValue (as `ptr`). */
    private function erasedBaseArray(string $slot): string
    {
        $bl = $this->ssa->allocReg();
        $out = '  ' . $bl . ' = load i64, ptr ' . $slot . "\n";
        $ar = $this->ssa->allocReg();
        $out .= '  ' . $ar . ' = and i64 ' . $bl . ", 281474976710655\n";
        $ap = $this->ssa->allocReg();
        $out .= '  ' . $ap . ' = inttoptr i64 ' . $ar . " to ptr\n";
        $this->lastValue = $ap;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** @var array<string, ?Type> scratch alloca → the scalar / string / object param type it re-boxes by */
    private array $byRefScalarTmps = [];

    /** A raw scalar by-ref param a cell lvalue must be decoded for. */
    private function isByRefScalarParam(Type $pt): bool
    {
        $k = $pt->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL;
    }

    /**
     * The MIRROR of {@see byRefNeedsCellUnbox}: a CONCRETE lvalue handed to a
     * CELL-typed by-ref param. The caller's slot holds a raw word while the
     * callee reads a tagged cell, so `bindParam(mixed &$var)` given an `int`
     * local read back `float(1.5E-323)` — the denormal signature of a raw word
     * read as a cell. A TYPED by-ref param (`int &$n`) was always right; that
     * is the discriminator.
     *
     * KIND_UNKNOWN on either side is left alone: it can hold either shape, and
     * guessing is what put a raw pointer in a cell slot before.
     * @param Type[] $ptypes
     */
    private function byRefNeedsCellBox(Node $a, array $ptypes, int $ai): bool
    {
        $pt = $ptypes[$ai] ?? null;
        if ($pt === null || $pt->kind !== Type::KIND_CELL || $this->isBoxedViewArg($a)) { return false; }
        $ak = $a->type->kind;
        return $ak === Type::KIND_INT || $ak === Type::KIND_BOOL
            || $ak === Type::KIND_FLOAT || $ak === Type::KIND_STRING
            || $ak === Type::KIND_NULL || $ak === Type::KIND_OBJ
            || $a->type->isArray();
    }

    /**
     * Prologue for {@see byRefNeedsCellBox}: box the caller's raw slot into a
     * scratch CELL slot and hand the callee that address. Records the pair in
     * `$refBoxSlot` / `$refBoxTmp` for the caller to push onto its write-back
     * list; leaves the scratch address in lastValue.
     *
     * An ARRAY goes through the full `boxToCell`, which rebuilds it with boxed
     * elements ONLY when they are concrete — a cell/unknown-element array is
     * already self-describing and takes the flat `box_array`, so the buffer (and
     * with it the caller's aliasing) is untouched. A concrete-element array
     * cannot be handed over flat: the callee reads every element as a cell and
     * a raw int reads back as a denormal. Its write-back de-cellifies.
     */
    private function emitByRefCellBox(Node $a): string
    {
        $out = $this->byRefAddrOf($a);
        $slotAddr = $this->lastValue;
        $sp = $this->ssa->allocReg();
        $out .= '  ' . $sp . ' = inttoptr i64 ' . $slotAddr . " to ptr\n";
        $rv = $this->ssa->allocReg();
        $out .= '  ' . $rv . ' = load i64, ptr ' . $sp . "\n";
        $this->lastValue = $rv;
        $this->lastValueType = 'i64';
        if ($a->type->kind === Type::KIND_FLOAT) {
            // A float slot holds the double's BIT PATTERN. Coercing the i64 to
            // double CONVERTS it (1.5 came back as 4.6E+18); bitcast it and say
            // so, so box_float sees the value and not the bits as a number.
            $fb = $this->ssa->allocReg();
            $out .= '  ' . $fb . ' = bitcast i64 ' . $rv . " to double\n";
            $this->lastValue = $fb;
            $this->lastValueType = 'double';
        }
        $out .= $a->type->isArray()
            ? $this->boxToCell($a->type)
            : $this->boxToCellShallow($a->type);
        $tmp = $this->ssa->allocReg();
        $out .= '  ' . $tmp . " = alloca i64\n";
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $tmp . "\n";
        $taddr = $this->ssa->allocReg();
        $out .= '  ' . $taddr . ' = ptrtoint ptr ' . $tmp . " to i64\n";
        $out .= $this->noteThrowBack($slotAddr, $tmp, $a->type);
        $this->refBoxSlot = $slotAddr;
        $this->refBoxTmp = $tmp;
        $this->lastValue = $taddr;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Epilogue for {@see emitByRefCellBox}: read what the callee left in the
     * scratch cell and put it back in the caller's slot, in the caller's own
     * representation. Read back rather than assumed unchanged — an out-param is
     * the whole point of a by-ref argument.
     */
    private function emitByRefCellWriteBack(string $tmp, string $slotAddr, Type $t): string
    {
        $cv = $this->ssa->allocReg();
        $out = '  ' . $cv . ' = load i64, ptr ' . $tmp . "\n";
        $this->lastValue = $cv;
        $this->lastValueType = 'i64';
        // Strip the CONTAINER's tag first: `vec[cell]` is a RAW pointer whose
        // ELEMENTS are cells, and emitCellArrayToTyped inttoptr's what it is
        // given — handed the boxed array it dereferenced the tag bits.
        $out .= $this->unboxCellToType($t);
        // A CONCRETE-element array slot then takes the de-cellify rebuild, the
        // same boundary `uasort`'s writeback uses.
        if ($this->needsDeCellify($t, Type::vec(Type::cell()))) {
            $out .= $this->emitCellArrayToTyped($t);
        }
        $out .= $this->coerceToI64();
        $sp = $this->ssa->allocReg();
        $out .= '  ' . $sp . ' = inttoptr i64 ' . $slotAddr . " to ptr\n";
        return $out . '  store i64 ' . $this->lastValue . ', ptr ' . $sp . "\n";
    }

    /**
     * The `#[\NoDiscard]` warning for a call whose result is thrown away, or ''.
     *
     * `(void) f();` and `$_ = f();` both stay quiet — the first via the
     * `voidCast` marker, the second because an assignment is a StoreLocal and
     * never reaches this loop's call arms. `if (f()) {}` is a condition, not a
     * block statement, so it is a USE. All three match php.
     */
    private function emitNoDiscardWarn(Node $s): string
    {
        $k = $s->kind;
        $msg = '';
        if ($k === Node::KIND_CALL) {
            if ($this->callIsVoidCast($s)) { return ''; }
            $msg = $this->noDiscardFns[$this->callFunction($s)] ?? '';
        } elseif ($k === Node::KIND_METHOD_CALL) {
            if ($this->methodCallIsVoidCast($s)) { return ''; }
            $msg = $this->noDiscardMethodMsg($this->staticClassOf($this->methodCallObject($s)),
                $this->methodCallMethod($s));
        } elseif ($k === Node::KIND_STATIC_CALL) {
            if ($this->staticCallIsVoidCast($s)) { return ''; }
            $msg = $this->noDiscardMethodMsg(\ltrim($this->staticCallClass($s), '\\'),
                $this->staticCallMethod($s));
        } else {
            return '';
        }
        if ($msg === '') { return ''; }
        return $this->emitDiagnosticLine('Warning', $msg, $s->line);
    }

    /** php's spelling of a callee symbol: `Cls__m` is `Cls::m`, split at the class
     *  prefix (a method name may itself start with `__`). */
    private function fnDisplayName(string $fnKey): string
    {
        for ($p = \strpos($fnKey, '__'); $p !== false && $p > 0; $p = \strpos($fnKey, '__', $p + 1)) {
            $cls = \substr($fnKey, 0, $p);
            if (isset($this->classes[$cls])) { return $cls . '::' . \substr($fnKey, $p + 2); }
        }
        return $fnKey;
    }

    /** Keyed by the DECLARING class — an ABSTRACT or interface declaration never
     *  registers one, so it does not propagate to the concrete implementation. */
    private function noDiscardMethodMsg(string $class, string $method): string
    {
        if ($class === '') { return ''; }
        $decl = $this->resolveMethodClass($class, $method);
        if ($decl === '') { $decl = $class; }
        return $this->noDiscardMethods[$decl . '::' . $method] ?? '';
    }

    /** Subclass-typed reads of the call nodes (T5: a base-typed read resolves
     *  by OFFSET and would pick the wrong slot). */
    private function callIsVoidCast(Call $n): bool { return $n->voidCast; }
    private function callFunction(Call $n): string { return $n->function; }
    private function methodCallIsVoidCast(MethodCall_ $n): bool { return $n->voidCast; }
    private function methodCallObject(MethodCall_ $n): Node { return $n->object; }
    private function methodCallMethod(MethodCall_ $n): string { return $n->method; }
    private function staticCallIsVoidCast(StaticCall_ $n): bool { return $n->voidCast; }
    private function staticCallClass(StaticCall_ $n): string { return $n->class; }
    private function staticCallMethod(StaticCall_ $n): string { return $n->method; }

    /**
     * php evaluates EVERY argument written at a call site, but the callee has
     * parameters for only the first `arity` of them and the emitted call must
     * match its `declare` ({@see EmitLlvm::faCallArgs}). Evaluate the surplus
     * here, in source order, and drop the value — same ownership rule as an
     * expression in statement position, so a fresh owned result is released
     * rather than leaked.
     *
     * A func-args callee is skipped: {@see EmitLlvm::faPush} already evaluates
     * the same nodes into the overflow array, and evaluating them twice would
     * run their side effects twice.
     * @param Node[] $args
     */
    private function surplusArgEffects(string $callee, array $args, int $recvParams = 0): string
    {
        if ($this->sigs->usesFuncArgs[$callee] ?? false) { return ''; }
        $out = '';
        foreach ($this->faSurplusArgs($callee, $args, $recvParams) as $a) {
            $out .= $this->emitNode($a);
            $out .= $this->emitDiscardedCallRelease($a);
        }
        return $out;
    }

    private function emitDiscardedCallRelease(Node $s): string
    {
        $k = $s->kind;
        // A catch without a variable: nothing binds the exception it took.
        if ($k === Node::KIND_CAUGHT_VALUE) { return $this->rcReleaseReg($this->lastValue, 'obj'); }
        // `yield $v;` as a statement: nothing takes the sent value it moved out.
        if ($k === Node::KIND_YIELD) { return $this->rcReleaseReg($this->lastValue, 'cell'); }
        // A value block discarded as a statement: its result is its last
        // statement's, which {@see visitBlock} left owned.
        if ($k === Node::KIND_BLOCK && $s->type->kind !== Type::KIND_VOID) {
            $kids = $s->children();
            $n = \count($kids);
            return $n === 0 ? '' : $this->emitDiscardedCallRelease($kids[$n - 1]);
        }
        // A conditional in STATEMENT position (`$c ? f() : $s;`) now owns a +1
        // from whichever arm ran, so the discarded value must be dropped.
        if ($this->condOwnsResult($s)) {
            $cf = $this->condFlavor($s->type);
            return $cf === '' ? '' : $this->rcReleaseReg($this->lastValue, $cf);
        }
        // A declared-`array` callee hands back its erased array at +1.
        if (!($this->lastCallWasBuiltin && $k === Node::KIND_CALL) && $this->own->erasedArrayCall($s)) {
            return $this->rcReleaseReg($this->lastValue, \Compile\Mir\Ownership::ERASED_ARR);
        }
        if ($k === Node::KIND_CALL) {
            // Free-function call: only a USER function reliably +1-owns its
            // result. Builtins vary (some return borrowed elements), so a hit
            // in fnParamTypes is the evidence that a user body was called.
            //
            // It is not evidence on its own. `emitCall` consults `emitBuiltin`
            // BEFORE `definedFns`, so a codegen builtin SHADOWS a same-named
            // PHP body — nine names ship both today (strpos, array_keys,
            // array_values, current, key, …) and that pairing is the bootstrap
            // shim a new builtin travels with. For those the name is in
            // paramTypes while the emitted code is the builtin, and releasing
            // its result is a release of something the caller never owned.
            // Ask what was actually EMITTED.
            $fname = $s->function;
            // `array_pop($a);` / `array_shift($a);` as a statement: the builtin
            // MOVES the element out of the array — its owner is whoever consumes
            // the call ({@see EmitLlvm::isFreshStringTemp}'s cast arm) — so a
            // discarded one is dropped here. SplFixedArray::setSize trims by
            // popping and kept every popped token.
            if ($this->lastCallWasBuiltin && ($fname === 'array_pop' || $fname === 'array_shift')) {
                $pk = $s->type->kind;
                $pf = ($pk === Type::KIND_CELL || $pk === Type::KIND_UNKNOWN) ? 'cell'
                    : ($this->isClosureValueType($s->type) ? 'closure' : $this->discardReleaseFlavor($s->type));
                if ($pf === '') { return ''; }
                $out = $this->coerceToI64();
                return $out . $this->rcReleaseReg($this->lastValue, $pf);
            }
            // A MINTING builtin (`json_decode('[]');`, `str_repeat(…);`) hands its
            // result at +1 like a body does; nothing binds it, so drop it here —
            // Laravel's JsonResponse::setData leaked one array per request. A
            // borrowing builtin classifies Borrow and is left alone.
            if ($this->lastCallWasBuiltin) {
                if ($this->own->classifyTemp($s, true) <= 0) { return ''; }
                $bf = $this->isClosureValueType($s->type) ? 'closure' : $this->discardReleaseFlavor($s->type);
                if ($bf === '') { return ''; }
                return $this->coerceToI64() . $this->rcReleaseReg($this->lastValue, $bf);
            }
            if (!isset($this->sigs->paramTypes[$fname])) { return ''; }
        } elseif ($k === Node::KIND_NEW_OBJ) {
            // `new C();` in statement position: nobody binds the +1, php destroys it here.
        } elseif ($k !== Node::KIND_METHOD_CALL && $k !== Node::KIND_STATIC_CALL && $k !== Node::KIND_INVOKE) {
            // An invoke returns under the same +1 convention ({@see \Compile\Mir\Ownership::tempCellOwned}).
            return '';
        }
        // A returned closure is +1 like an object ({@see InsertMemoryOps::isOwnedObj});
        // discardReleaseFlavor leaves closures out for its container callers.
        $flavor = $this->isClosureValueType($s->type) ? 'closure' : $this->discardReleaseFlavor($s->type);
        if ($flavor === '') { return ''; }
        $pre = $k === Node::KIND_NEW_OBJ ? $this->coerceToI64() : '';
        return $pre . $this->rcReleaseReg($this->lastValue, $flavor);
    }

    /**
     * Emit a `...$arr` operand as the array POINTER the fill helpers read. A
     * CELL operand (a foreach value of an erased array, a `mixed` local) is a
     * NaN-boxed word: dereferencing it as a pointer faulted on the tag bits.
     */
    private function emitSpreadOperand(Node $operand): string
    {
        $out = $this->emitNode($operand);
        $k = $operand->type->kind;
        return $out . ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN ? $this->cellToPtr() : $this->coerceToPtr());
    }

    private function isScalarKind(string $k): bool
    {
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL || $k === Type::KIND_STRING;
    }

    /**
     * Fixed-arity spread expansion for a KNOWN callee: read the elements of the
     * runtime array `$arrReg` filling the callee's params `[$firstParam ..
     * count($ptypes))`. Each element is boxed to a tagged cell when the target
     * param is tagged/cell and the source element is a concrete scalar (the
     * same boundary rule the inline call-site spread arms use). Returns the IR
     * plus the SSA i64 regs for the produced args (caller appends them to its
     * own arg list with the right separators / `$this` offset).
     * A spread supplies exactly `count($arr)` arguments, so every DEFAULTED
     * param the array does not reach takes its default — `$fnKey` names the
     * callee whose defaults those are. The length is a run-time property, so
     * each defaulted param selects between its element and its default;
     * reading element `k` unconditionally handed `__construct(string $t = '-')`
     * a word from past the end and the callee dereferenced it (SIGSEGV on
     * `$stmt->fetchAll(PDO::FETCH_CLASS, 'Row', [])`).
     *
     * @param Type[] $ptypes
     * @param array<int,bool> $tmask
     * @return array{0:string,1:string[]}
     */
    private function emitSpreadFill(string $arrReg, int $firstParam, array $ptypes,
                                    array $tmask, ?Type $elemType, string $fnKey = '', ?Type $arrType = null,
                                    string $outBuf = ''): array
    {
        $this->spreadBindFilled = -1;
        $this->spreadBindDirect = null;
        $out = '';
        $regs = [];
        $n = \count($ptypes);
        $pdefs = $fnKey !== '' ? ($this->sigs->paramDefaults[$fnKey] ?? []) : [];
        // A variadic PHP parameter is represented in MIR as ONE vec parameter.
        // Dynamic method fallback reaches this helper after the original spread
        // node has already been preserved, so expanding the source array into
        // scalar arguments would call `m($this, firstElement)` against a callee
        // that expects `m($this, vec)`. Pass the raw array pointer as that one
        // parameter when the source and target element representations agree.
        // Incompatible/erased element representations deliberately retain the
        // old path until a cell-array conversion fact is available; never guess
        // that an arbitrary cell is a typed array.
        $vmask = $fnKey !== '' ? ($this->sigs->variadicParams[$fnKey] ?? []) : [];
        $this->spreadFillOwned = [];
        if (($vmask[$firstParam] ?? false) && $firstParam < $n) {
            $target = $ptypes[$firstParam]->element ?? null;
            $compatible = $target === null
                || $target->kind === Type::KIND_CELL
                || $target->kind === Type::KIND_UNKNOWN
                || ($elemType !== null && $elemType->kind === $target->kind);
            if ($compatible) {
                $raw = $this->ssa->allocReg();
                $out .= '  ' . $raw . ' = ptrtoint ptr ' . $arrReg . " to i64\n";
                return [$out, [$raw]];
            }
            if ($target !== null
                && ($elemType === null
                    || $elemType->kind === Type::KIND_CELL
                    || $elemType->kind === Type::KIND_UNKNOWN)) {
                // A synthesized PHP helper receives `mixed[]` (boxed cells),
                // while a concrete variadic target expects a raw vec<T>. Rebuild
                // the vector through the existing de-cellify boundary instead of
                // handing tagged words to the typed method body.
                $srcI = $this->ssa->allocReg();
                $out .= '  ' . $srcI . ' = ptrtoint ptr ' . $arrReg . " to i64\n";
                $this->lastValue = $srcI;
                $this->lastValueType = 'i64';
                // For a caller that releases it ({@see $spreadFillReleases}) a co-owning
                // copy: the pack is borrowed, and the copy is the call's own temp.
                $own = $this->spreadFillReleases;
                $out .= $this->emitCellArrayToTyped(Type::vec($target), $own);
                $out .= $this->coerceToI64();
                if ($own) { $this->spreadFillOwned[] = [$this->lastValue, $this->discardReleaseFlavor(Type::vec($target))]; }
                return [$out, [$this->lastValue]];
            }
        }
        $cnt = '';
        // php binds a string key of an unpacked array to the parameter of that name
        // (`f(...$pos, name: v)` is folded to such an array, {@see LowerFns::foldSpreadNamed}).
        // The positional run is the int-keyed prefix; a param takes its positional
        // element, else its named one, else its default. A string key that names no
        // parameter goes to the variadic, keyed — or, without one, is php's Error.
        $keyed = $this->spreadMayBeKeyed($arrType) && $fnKey !== '' && isset($this->sigs->paramNames[$fnKey]);
        $pnames = $keyed ? $this->sigs->paramNames[$fnKey] : [];
        $bound = $this->emitSpreadBind($arrReg, $firstParam, $ptypes, $tmask, $elemType, $fnKey, $keyed, $pnames, $outBuf);
        if ($bound !== null) { return $bound; }
        $hit = [];
        $npos = '';
        /** @var array<int,string> $byK */
        $byK = [];
        if ($keyed) {
            $out .= $this->arrayCountFromPtrIr($arrReg);
            $cnt = $this->lastValue;
            $hasVariadic = false;
            for ($k = $firstParam; $k < $n; $k = $k + 1) {
                if ($vmask[$k] ?? false) { $hasVariadic = true; continue; }
                $pn = $pnames[$k] ?? '';
                if ($pn === '') { continue; }
                $byK[$k] = $pn;
            }
            [$hs, $hit, $npos] = $this->emitSpreadNameHits($arrReg, $byK, $cnt);
            $out .= $hs;
            if (!$hasVariadic) { $out .= $this->emitSpreadUnknownNameCheck($arrReg, $cnt, $npos, $hit, $byK); }
        }
        for ($k = $firstParam; $k < $n; $k = $k + 1) {
            if ($k > $firstParam && ($vmask[$k] ?? false)) {
                // Fixed params first, then the variadic: the rest of the pack, renumbered,
                // is its ONE vec argument ($k == $firstParam is the whole array, above).
                $tel = $ptypes[$k]->element ?? null;
                if ($tel === null || $tel->kind === Type::KIND_UNKNOWN) {
                    // An erased pack element (`array ...$xs`) reads the words in the repr the
                    // caller packs them — the source's own, when that is concrete.
                    $tel = $elemType !== null && $elemType->kind !== Type::KIND_UNKNOWN ? $elemType : Type::cell();
                }
                $srcI = $this->ssa->allocReg();
                $out .= '  ' . $srcI . ' = ptrtoint ptr ' . $arrReg . " to i64\n";
                $this->lastValue = $srcI;
                $this->lastValueType = 'i64';
                $out .= $this->emitCellArrayToTyped(Type::vec($tel), true, (string)($k - $firstParam), '',
                    $keyed ? \array_values($byK) : null);
                $out .= $this->coerceToI64();
                $regs[] = $this->lastValue;
                // The rest of the pack is a co-owning copy, the call's own temp.
                $this->spreadFillOwned[] = [$this->lastValue, $this->discardReleaseFlavor(Type::vec($tel))];
                break;
            }
            $ev = $this->ssa->allocReg();
            $out .= '  ' . $ev . ' = call i64 @__mir_array_value_at(ptr ' . $arrReg
                  . ', i64 ' . (string)($k - $firstParam) . ")\n";
            $posHas = '';
            if (isset($hit[$k])) {
                $posHas = $this->ssa->allocReg();
                $out .= '  ' . $posHas . ' = icmp ugt i64 ' . $npos . ', ' . (string)($k - $firstParam) . "\n";
                $nw = $this->ssa->allocReg();
                $out .= '  ' . $nw . ' = load i64, ptr ' . $hit[$k][1] . "\n";
                // A miss word is the boxed NULL, which a typed unbox below would refuse before the
                // default is chosen; a param nothing supplies keeps the past-the-end element word.
                $byName = $this->ssa->allocReg();
                $out .= '  ' . $byName . ' = select i1 ' . $hit[$k][0] . ', i64 ' . $nw . ', i64 ' . $ev . "\n";
                $pick = $this->ssa->allocReg();
                $out .= '  ' . $pick . ' = select i1 ' . $posHas . ', i64 ' . $ev . ', i64 ' . $byName . "\n";
                $ev = $pick;
            }
            if ($elemType === null || $elemType->kind === Type::KIND_CELL || $elemType->kind === Type::KIND_UNKNOWN) {
                // An erased pack may hold a raw-hinted buffer (a variadic `string ...$args`): its words are
                // untagged payloads, which only the buffer's own hint can say. Past the end of the pack the
                // word is a stray 0 that a raw hint would decode into a value; it stays 0, the missing
                // argument the default below replaces.
                if ($cnt === '') {
                    $out .= $this->arrayCountFromPtrIr($arrReg);
                    $cnt = $this->lastValue;
                }
                $real = $this->ssa->allocReg();
                $out .= '  ' . $real . ' = icmp ugt i64 ' . $cnt . ', ' . (string)($k - $firstParam) . "\n";
                if ($posHas !== '') {
                    $named = $this->ssa->allocReg();
                    $out .= '  ' . $named . ' = or i1 ' . $real . ', ' . $hit[$k][0] . "\n";
                    $real = $named;
                }
                $dec = $this->ssa->allocReg();
                $out .= '  ' . $dec . ' = call i64 @__mir_elem_decode(ptr ' . $arrReg . ', i64 ' . $ev . ")\n";
                $kept = $this->ssa->allocReg();
                $out .= '  ' . $kept . ' = select i1 ' . $real . ', i64 ' . $dec . ", i64 0\n";
                $ev = $kept;
            }
            $pt = $ptypes[$k] ?? null;
            $needBox = ($tmask[$k] ?? false)
                || ($pt !== null && $pt->kind === Type::KIND_CELL);
            if ($needBox && $elemType !== null
                && $elemType->kind !== Type::KIND_CELL
                && $elemType->kind !== Type::KIND_UNKNOWN) {
                $this->lastValue = $ev;
                $this->lastValueType = 'i64';
                $out .= $this->boxToCell($elemType);
                $ev = $this->lastValue;
            } elseif (!$needBox && $pt !== null
                && ($elemType === null
                    || $elemType->kind === Type::KIND_CELL
                    || $elemType->kind === Type::KIND_UNKNOWN)) {
                // The pack's element repr is not statically known — a mixed
                // literal (`[...['C', 5]]`) stores CELLS — and a tagged word
                // reaching a `string` param is dereferenced as a char*.
                // Unbox by the param's declared type; the helper is tag-aware,
                // so an already-raw element passes through unchanged.
                $this->lastValue = $ev;
                $this->lastValueType = 'i64';
                $out .= $this->unboxCellToType($pt);
                $out .= $this->coerceToI64();
                $ev = $this->lastValue;
            }
            // A raw scalar element bound to a scalar param of ANOTHER kind
            // (`new $c(...[1, 2])` into `string $a`): the callee reads the raw
            // word as its own representation (a char* of 1). Coerced through the
            // cell below, once the element is known to exist.
            $coerce = !$needBox && $pt !== null && $elemType !== null
                && $elemType->kind !== $pt->kind
                && $this->isScalarKind($elemType->kind) && $this->isScalarKind($pt->kind)
                && !($fnKey !== '' && ($this->sigs->refParams[$fnKey][$k] ?? false));
            $def = $pdefs[$k] ?? null;
            $has = '';
            if ($posHas !== '') {
                $has = $this->ssa->allocReg();
                $out .= '  ' . $has . ' = or i1 ' . $posHas . ', ' . $hit[$k][0] . "\n";
            }
            if ($def === null && $fnKey !== '' && !($vmask[$k] ?? false)) {
                // A required parameter the pack is too short for: php's ArgumentCountError.
                if ($cnt === '') {
                    $out .= $this->arrayCountFromPtrIr($arrReg);
                    $cnt = $this->lastValue;
                }
                $short = $this->ssa->allocReg();
                if ($has !== '') {
                    $out .= '  ' . $short . ' = xor i1 ' . $has . ", true\n";
                } else {
                    $out .= '  ' . $short . ' = icmp ule i64 ' . $cnt . ', ' . (string)($k - $firstParam) . "\n";
                }
                $out .= $this->emitThrowIf($short, 'ArgumentCountError',
                    'Too few arguments to function ' . $this->fnDisplayName($fnKey) . '()');
            }
            if ($def !== null) {
                if ($cnt === '') {
                    $out .= $this->arrayCountFromPtrIr($arrReg);
                    $cnt = $this->lastValue;
                }
                $out .= $this->emitParamDefault($def, $pt, $tmask[$k] ?? false);
                $dv = $this->lastValue;
                if ($has === '') {
                    $has = $this->ssa->allocReg();
                    $out .= '  ' . $has . ' = icmp ugt i64 ' . $cnt . ', '
                          . (string)($k - $firstParam) . "\n";
                }
                if ($coerce) {
                    // Past the end of the pack `$ev` is a stray word: coerce only a real element.
                    $cs = $this->ssa->allocReg();
                    $cL = $this->ssa->allocLabel('spread.coerce');
                    $eL = $this->ssa->allocLabel('spread.coerce.end');
                    $out .= '  ' . $cs . " = alloca i64\n  store i64 0, ptr " . $cs . "\n";
                    $out .= '  br i1 ' . $has . ', label %' . $cL . ', label %' . $eL . "\n" . $cL . ":\n";
                    $this->lastValue = $ev;
                    $this->lastValueType = 'i64';
                    $out .= $this->boxToCell($elemType);
                    $out .= $this->unboxCellToType($pt);
                    $out .= $this->coerceToI64();
                    $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $cs . "\n  br label %" . $eL . "\n" . $eL . ":\n";
                    $ev = $this->ssa->allocReg();
                    $out .= '  ' . $ev . ' = load i64, ptr ' . $cs . "\n";
                    $coerce = false;
                }
                $sel = $this->ssa->allocReg();
                $out .= '  ' . $sel . ' = select i1 ' . $has . ', i64 ' . $ev
                      . ', i64 ' . $dv . "\n";
                $ev = $sel;
            }
            if ($coerce) {
                $this->lastValue = $ev;
                $this->lastValueType = 'i64';
                $out .= $this->boxToCell($elemType);
                $out .= $this->unboxCellToType($pt);
                $out .= $this->coerceToI64();
                $ev = $this->lastValue;
            }
            // A BY-REF parameter dereferences what it is handed: a VALUE from
            // the pack crashed it. php binds the pack's element, a temporary
            // nobody reads again — a scratch slot holding the value is that.
            if ($fnKey !== '' && ($this->sigs->refParams[$fnKey][$k] ?? false)) {
                $rs = $this->ssa->allocReg();
                $out .= '  ' . $rs . " = alloca i64\n";
                $out .= '  store i64 ' . $ev . ', ptr ' . $rs . "\n";
                $ra = $this->ssa->allocReg();
                $out .= '  ' . $ra . ' = ptrtoint ptr ' . $rs . " to i64\n";
                $ev = $ra;
                // An element that IS a reference (`...$xs` into a by-ref
                // parameter makes every element one, {@see LowerFns::lowerRefSpread})
                // binds the parameter to its box: a cell slot, so only a cell
                // parameter takes it.
                if ($pt === null || $pt->kind === Type::KIND_CELL || $pt->kind === Type::KIND_UNKNOWN) {
                    $rw = $this->ssa->allocReg();
                    $out .= '  ' . $rw . ' = call i64 @__mir_array_raw_value_at(ptr ' . $arrReg
                          . ', i64 ' . (string)($k - $firstParam) . ")\n";
                    $tg = $this->ssa->allocReg();
                    $out .= '  ' . $tg . ' = and i64 ' . $rw . ', ' . (string)(~\Compile\MemoryAbi::CELL_PAYLOAD_MASK) . "\n";
                    $isr = $this->ssa->allocReg();
                    $out .= '  ' . $isr . ' = icmp eq i64 ' . $tg . ', ' . (string)\Compile\MemoryAbi::CELL_REF_TAG_BITS . "\n";
                    $bx = $this->ssa->allocReg();
                    $out .= '  ' . $bx . ' = and i64 ' . $rw . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                    $sel = $this->ssa->allocReg();
                    $out .= '  ' . $sel . ' = select i1 ' . $isr . ', i64 ' . $bx . ', i64 ' . $ra . "\n";
                    $ev = $sel;
                }
            }
            $regs[] = $ev;
        }
        return [$out, $regs];
    }

    /**
     * IR computing the by-ref address for arg `$a`, leaving the i64 value
     * (a box pointer) in `$this->lastValue`. A by-ref param already holds
     * an address — forward it; a plain local passes its slot address. Call
     * only when {@see argIsByRef} is true.
     */
    /**
     * Emit IR for omitted trailing args of `$fnKey`, starting at param index
     * `$firstMissingIdx`. Produces the constant default value of each missing
     * param (or `i64 0` for a null/absent default) and records the argument-
     * list suffix in {@see $lastPadArgs}. No-op when the call already supplies
     * every param (or the callee signature is unknown). `$haveArgs` says the
     * caller's arg list is already non-empty (so the suffix needs a leading
     * comma); false for a zero-arg call whose first pad value opens the list.
     */
    /** Words the binder stored to {@see emitSpreadFill}'s `$outBuf` (its whole result), or -1. */
    private int $spreadBindFilled = -1;

    /**
     * Set with {@see $spreadBindFilled} when the fill is the binder call alone: its descriptor and
     * site operands, so the caller can make that call itself instead of through a fill helper.
     * @var array{0:string,1:string}|null
     */
    private ?array $spreadBindDirect = null;

    /**
     * {@see emitSpreadFill}'s fixed parameters bound by the module's table-driven binder
     * ({@see spreadBindHelper}): one call with a content-named descriptor, then a load per
     * parameter and a select per defaulted one, instead of the decode, coercion and arity IR per
     * parameter. Null when the fill keeps its inline form: a concrete pack element (boxed or
     * coerced per kind), a by-ref parameter, a default that is not a scalar constant (it would
     * run after the later parameters' coercions), or a boundary state the binder does not model.
     *
     * With `$outBuf` the words go to that buffer and {@see $spreadBindFilled} says how many.
     *
     * @param Type[] $ptypes
     * @param array<int,bool> $tmask
     * @param array<int,string> $pnames
     * @return array{0:string,1:string[]}|null
     */
    private function emitSpreadBind(string $arrReg, int $firstParam, array $ptypes, array $tmask, ?Type $elemType,
                                    string $fnKey, bool $keyed, array $pnames, string $outBuf): ?array
    {
        if ($elemType !== null && $elemType->kind !== Type::KIND_CELL && $elemType->kind !== Type::KIND_UNKNOWN) { return null; }
        if ($this->collectCellStrOwn || $this->intGuardOff || $this->unboxPropCtx !== '') { return null; }
        $n = \count($ptypes);
        $vmask = $fnKey !== '' ? ($this->sigs->variadicParams[$fnKey] ?? []) : [];
        $refs = $fnKey !== '' ? ($this->sigs->refParams[$fnKey] ?? []) : [];
        $pdefs = $fnKey !== '' ? ($this->sigs->paramDefaults[$fnKey] ?? []) : [];
        $end = $n;
        for ($k = $n - 1; $k > $firstParam; $k = $k - 1) {
            if ($vmask[$k] ?? false) { $end = $k; }
        }
        $hasVariadic = $end < $n;
        $m = $end - $firstParam;
        if ($m < 1 || $m > 62) { return null; }
        for ($k = $firstParam; $k < $end; $k = $k + 1) {
            if ($refs[$k] ?? false) { return null; }
            $def = $pdefs[$k] ?? null;
            if ($def !== null && !$this->isScalarConstNode($def)) { return null; }
        }
        $fn = $this->spreadBindHelper();
        if ($fn === '') { return null; }
        $slots = [];
        /** @var array<int,string> $byK */
        $byK = [];
        $anyReq = false;
        /** @var array<int,bool> $constDef */
        $constDef = [];
        for ($k = $firstParam; $k < $end; $k = $k + 1) {
            $pt = $ptypes[$k] ?? null;
            $needBox = ($tmask[$k] ?? false) || ($pt !== null && $pt->kind === Type::KIND_CELL);
            $info = \Compile\MemoryAbi::SPREAD_BIND_KIND_NONE;
            if (!$needBox && $pt !== null) {
                $info = $this->spreadBindKind($pt);
                if ($this->rt->needsRefCells) { $info = $info | \Compile\MemoryAbi::SPREAD_BIND_DEREF; }
            }
            $def = $pdefs[$k] ?? null;
            $cd = 'i64 0';
            if ($def === null && $fnKey !== '') {
                $info = $info | \Compile\MemoryAbi::SPREAD_BIND_REQUIRED;
                $anyReq = true;
            } elseif ($def !== null) {
                $c = $this->spreadBindConstDefault($def, $pt, $tmask[$k] ?? false);
                if ($c !== null) {
                    $info = $info | \Compile\MemoryAbi::SPREAD_BIND_HAS_DEFAULT;
                    $cd = 'i64 ' . $c;
                    $constDef[$k] = true;
                }
            }
            $pn = $keyed ? ($pnames[$k] ?? '') : '';
            if ($pn !== '') { $byK[$k] = $pn; }
            $slots[] = 'i64 ' . (string)$info;
            $slots[] = $pn !== '' ? 'i64 ptrtoint (ptr ' . $this->litStr($pn) . ' to i64)' : 'i64 0';
            $slots[] = $cd;
        }
        $flags = 0;
        $bk = 'i64 0';
        $bkc = 0;
        if ($keyed) {
            $flags = \Compile\MemoryAbi::SPREAD_BIND_FLAG_KEYED;
            if (!$hasVariadic) {
                $flags = $flags | \Compile\MemoryAbi::SPREAD_BIND_FLAG_CHECK_NAMES;
                $bk = 'i64 ptrtoint (ptr ' . $this->spreadNamesTable($byK) . ' to i64)';
                $bkc = \count($byK);
            }
        }
        $ace = $anyReq
            ? 'i64 ptrtoint (ptr ' . $this->litStr('Too few arguments to function ' . $this->fnDisplayName($fnKey) . '()') . ' to i64)'
            : 'i64 0';
        $words = ['i64 ' . (string)$m, 'i64 ' . (string)$flags, $bk, 'i64 ' . (string)$bkc, $ace];
        foreach ($slots as $s) { $words[] = $s; }
        $init = '[' . (string)\count($words) . ' x i64] [' . \implode(', ', $words) . ']';
        $desc = $this->litTableSym('@.spb.', $init);
        if ($desc[1]) {
            $this->litTableBodies .= $desc[0] . ' = private unnamed_addr constant ' . $init . ", align 8\n";
        }
        $out = '';
        $site = 'i64 0, ptr null';
        if (($flags & \Compile\MemoryAbi::SPREAD_BIND_FLAG_CHECK_NAMES) !== 0) {
            // As {@see emitSpreadUnknownNameCheck}: the binder raises the name Error at this site.
            $inSite = $this->btLineOverride !== '' && $this->ssa === $this->btLineOverrideSsa;
            $site = !$inSite && $this->cellSinkFnOverride !== null
                ? 'i64 0, ptr ' . $this->strLitId($this->pool->intern($this->sourceFile))
                : $this->siteTraceArgs(0, $out);
        }
        $buf = $outBuf;
        if ($buf === '') {
            $buf = $this->ssa->allocReg();
            $out .= '  ' . $buf . ' = alloca [' . (string)$m . " x i64]\n";
        }
        $direct = $outBuf !== '' && $out === '' && !$hasVariadic;
        $mask = $this->ssa->allocReg();
        $out .= '  ' . $mask . ' = call i64 ' . $fn . '(ptr ' . $arrReg . ', ptr ' . $desc[0] . ', ptr ' . $buf . ', ' . $site . ")\n";
        $regs = [];
        for ($j = 0; $j < $m; $j = $j + 1) {
            $k = $firstParam + $j;
            $def = isset($constDef[$k]) ? null : ($pdefs[$k] ?? null);
            if ($def !== null) { $direct = false; }
            if ($outBuf !== '' && $def === null) { continue; }
            $gp = $this->ssa->allocReg();
            $v = $this->ssa->allocReg();
            $out .= '  ' . $gp . ' = getelementptr inbounds i64, ptr ' . $buf . ', i64 ' . (string)$j . "\n";
            $out .= '  ' . $v . ' = load i64, ptr ' . $gp . "\n";
            if ($def !== null) {
                $out .= $this->emitParamDefault($def, $ptypes[$k] ?? null, $tmask[$k] ?? false);
                $dv = $this->lastValue;
                $sh = $this->ssa->allocReg();
                $bit = $this->ssa->allocReg();
                $sel = $this->ssa->allocReg();
                $out .= '  ' . $sh . ' = lshr i64 ' . $mask . ', ' . (string)$j . "\n";
                $out .= '  ' . $bit . ' = trunc i64 ' . $sh . " to i1\n";
                $out .= '  ' . $sel . ' = select i1 ' . $bit . ', i64 ' . $v . ', i64 ' . $dv . "\n";
                $v = $sel;
                if ($outBuf !== '') {
                    $out .= '  store i64 ' . $v . ', ptr ' . $gp . "\n";
                    continue;
                }
            }
            $regs[] = $v;
        }
        $filled = $m;
        if ($hasVariadic) {
            // The rest of the pack, renumbered, is the variadic's ONE vec argument (as the inline fill).
            $tel = $ptypes[$end]->element ?? null;
            if ($tel === null || $tel->kind === Type::KIND_UNKNOWN) {
                $tel = $elemType !== null && $elemType->kind !== Type::KIND_UNKNOWN ? $elemType : Type::cell();
            }
            $srcI = $this->ssa->allocReg();
            $out .= '  ' . $srcI . ' = ptrtoint ptr ' . $arrReg . " to i64\n";
            $this->lastValue = $srcI;
            $this->lastValueType = 'i64';
            $out .= $this->emitCellArrayToTyped(Type::vec($tel), true, (string)$m, '',
                $keyed ? \array_values($byK) : null);
            $out .= $this->coerceToI64();
            $this->spreadFillOwned[] = [$this->lastValue, $this->discardReleaseFlavor(Type::vec($tel))];
            if ($outBuf !== '') {
                $gp = $this->ssa->allocReg();
                $out .= '  ' . $gp . ' = getelementptr inbounds i64, ptr ' . $buf . ', i64 ' . (string)$m . "\n";
                $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $gp . "\n";
            } else {
                $regs[] = $this->lastValue;
            }
            $filled = $filled + 1;
        }
        if ($outBuf !== '') {
            $this->spreadBindFilled = $filled;
            $this->spreadBindDirect = $direct ? [$desc[0], $site] : null;
            return [$out, []];
        }
        return [$out, $regs];
    }

    /**
     * A default the descriptor can carry: what {@see emitParamDefault} leaves for it as a
     * constant — a literal word, or one cast of a constant expression — else null (the site keeps
     * its select). The probe's IR is discarded.
     */
    private function spreadBindConstDefault(Node $def, ?Type $pt, bool $tagged): ?string
    {
        $keep = $this->lastValue;
        $keepT = $this->lastValueType;
        $ir = $this->emitParamDefault($def, $pt, $tagged);
        $v = $this->lastValue;
        $this->lastValue = $keep;
        $this->lastValueType = $keepT;
        if ($ir === '') { return \preg_match('/^-?[0-9]+$/', $v) === 1 ? $v : null; }
        if (\preg_match('/^  (%[A-Za-z0-9_.]+) = (ptrtoint|bitcast) (ptr|double) ([^\n]+) to i64\n$/', $ir, $mm) === 1 && $mm[1] === $v) {
            return $mm[2] . ' (' . $mm[3] . ' ' . $mm[4] . ' to i64)';
        }
        return null;
    }

    /**
     * A default {@see emitSpreadBind} may evaluate after the binder ran: a scalar literal, or a
     * `[]` that is the immortal empty-array singleton ({@see emitArrayLitUnified}).
     */
    private function isScalarConstNode(Node $n): bool
    {
        $k = $n->kind;
        if ($n instanceof ArrayLit) {
            return \count($n->elements) === 0 && $n->allocKind !== \Compile\Mir\AllocationKind::ARENA
                && \Compile\Debug::$emptyArraySingleton;
        }
        return $k === Node::KIND_INT_CONST || $k === Node::KIND_FLOAT_CONST || $k === Node::KIND_STRING_CONST
            || $k === Node::KIND_BOOL_CONST || $k === Node::KIND_NULL_CONST;
    }

    /**
     * The binder's kind (+ array conform code) for a cell bound to `$pt`: the arms of
     * {@see unboxCellToTypeRaw}, in its order.
     */
    private function spreadBindKind(Type $pt): int
    {
        $pk = $pt->kind;
        if ($pk === Type::KIND_BOOL) { return \Compile\MemoryAbi::SPREAD_BIND_KIND_BOOL; }
        if ($pk === Type::KIND_INT) { return \Compile\MemoryAbi::SPREAD_BIND_KIND_INT; }
        if ($pk === Type::KIND_FLOAT) { return \Compile\MemoryAbi::SPREAD_BIND_KIND_FLOAT; }
        if ($pk === Type::KIND_OBJ && $pt->class !== null && isset($this->enums[$pt->class])) {
            return \Compile\MemoryAbi::SPREAD_BIND_KIND_ENUM;
        }
        if ($pk === Type::KIND_STRING) { return \Compile\MemoryAbi::SPREAD_BIND_KIND_STRING; }
        if ($pk === Type::KIND_CLOSURE && ($pt->class ?? '') === '') { return \Compile\MemoryAbi::SPREAD_BIND_KIND_CALLABLE; }
        if ($pk === Type::KIND_ARRAY || $pk === Type::KIND_OBJ || $pk === Type::KIND_CLOSURE || $pk === Type::KIND_UNION) {
            $code = 0;
            if (($pt->isVec() || $pt->isAssoc()) && !$pt->isShape() && $pt->element !== null) {
                $c = $this->elementHintCodeForType($pt->element);
                if ($c !== null && $c !== \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) { $code = $c; }
            }
            return \Compile\MemoryAbi::SPREAD_BIND_KIND_PTR | ($code << \Compile\MemoryAbi::SPREAD_BIND_CONFORM_SHIFT);
        }
        return \Compile\MemoryAbi::SPREAD_BIND_KIND_NONE;
    }

    /**
     * `i64 (ptr arr, ptr desc, ptr out, i64 btline, ptr btfile)`, once per module: bind an erased
     * pack to the fixed parameters a {@see emitSpreadBind} descriptor lists, in the inline fill's
     * order — the string keys naming parameters (php's Error for an unbound one), then per
     * parameter its positional or named element, decoded, coerced by kind through the same helpers
     * {@see unboxCellToTypeRaw} calls, and ArgumentCountError for a required one the pack lacks.
     * Stores the words to `out`, returns the mask of parameters the pack supplied. Module-internal:
     * the int coercion and the raise helpers it calls are.
     * '' when TypeError or ArgumentCountError has no raise helper.
     */
    private function spreadBindHelper(): string
    {
        $key = 'spbind';
        if (isset($this->dynamicMethodHelpers[$key])) {
            return $this->dynamicMethodHelpers[$key] === '' ? '' : '@' . $this->mirHelperSym('__mc_spbind');
        }
        $coInt = $this->coIntHelper();
        $raise = $this->raiseHelper('ArgumentCountError');
        if ($coInt === '' || $raise === '') {
            $this->dynamicMethodHelpers[$key] = '';
            return '';
        }
        $sym = '@' . $this->mirHelperSym('__mc_spbind');
        $badkey = $this->spreadBadKeyHelper();
        $msgs = $this->coerceMsgTable(['Argument must be of type int, null given',
            'Argument must be of type int, array given', 'Argument must be of type int, string given',
            'Argument must be of type int, float given']);
        $this->rt->needsTagged = true;
        $this->rt->needsCellToIntArg = true;
        $this->rt->needsStrtol = true;
        $this->rt->needsCellToStrPtr = true;
        $this->rt->needsTaggedToStr = true;
        $this->rt->needsTaggedToFloat = true;
        $miss = '@' . \Compile\MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL;
        $mask = (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK;
        $slot0 = \Compile\MemoryAbi::SPREAD_BIND_SLOTS;
        // Optimized, each site inlines it against its constant descriptor and the loop folds away
        // to the straight-line fill: called, the frame and spills cost a dynamic static call 4 %.
        $attr = \Manticore\CompileArgs::$optLevel === '0' ? '' : ' alwaysinline';
        $ir = 'define internal i64 ' . $sym . "(ptr %arr, ptr %d, ptr %out, i64 %btline, ptr %btfile)" . $attr . " {\nentry:\n"
            . '  %np0 = getelementptr inbounds i64, ptr %d, i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_COUNT . "\n"
            . "  %n = load i64, ptr %np0\n"
            . '  %flp = getelementptr inbounds i64, ptr %d, i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_FLAGS . "\n"
            . "  %fl = load i64, ptr %flp\n"
            . "  %isnull = icmp eq ptr %arr, null\n"
            . "  %safe = select i1 %isnull, ptr @__mir_zero_word, ptr %arr\n"
            . "  %phys = load i64, ptr %safe\n"
            . '  %fwp = getelementptr inbounds i8, ptr %safe, i64 ' . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n"
            . "  %fw = load i64, ptr %fwp\n"
            . '  %tsh = lshr i64 %fw, ' . (string)\Compile\MemoryAbi::ARRAY_TOMB_SHIFT . "\n"
            . '  %tm0 = and i64 %tsh, ' . (string)\Compile\MemoryAbi::ARRAY_TOMB_VALUE_MASK . "\n"
            . "  %tm = select i1 %isnull, i64 0, i64 %tm0\n"
            . "  %cnt = sub i64 %phys, %tm\n"
            . '  %kf = and i64 %fl, ' . (string)\Compile\MemoryAbi::SPREAD_BIND_FLAG_KEYED . "\n"
            . "  %iskeyed = icmp ne i64 %kf, 0\n"
            . "  br i1 %iskeyed, label %nhead, label %bhead\n"
            . "nhead:\n"
            . "  %nj = phi i64 [ 0, %entry ], [ %nj1, %nnext ]\n"
            . "  %nsum = phi i64 [ 0, %entry ], [ %nsum1, %nnext ]\n"
            . "  %nmore = icmp ult i64 %nj, %n\n"
            . "  br i1 %nmore, label %nbody, label %ndone\n"
            . "nbody:\n"
            . '  %nix0 = mul i64 %nj, ' . (string)\Compile\MemoryAbi::SPREAD_BIND_SLOT_WORDS . "\n"
            . '  %nix = add i64 %nix0, ' . (string)($slot0 + 1) . "\n"
            . "  %nmp = getelementptr inbounds i64, ptr %d, i64 %nix\n"
            . "  %nmw = load i64, ptr %nmp\n"
            . "  %hasnm = icmp ne i64 %nmw, 0\n"
            . "  br i1 %hasnm, label %nlook, label %nnext\n"
            . "nlook:\n"
            . "  %nmptr = inttoptr i64 %nmw to ptr\n"
            . "  %lp = call ptr @__mir_array_lookup_str(ptr %arr, ptr %nmptr, i64 0, i64 0)\n"
            . "  br label %nnext\n"
            . "nnext:\n"
            . '  %lpx = phi ptr [ %lp, %nlook ], [ ' . $miss . ", %nbody ]\n"
            . '  %hit = icmp ne ptr %lpx, ' . $miss . "\n"
            . "  %hz = zext i1 %hit to i64\n"
            . "  %nsum1 = add i64 %nsum, %hz\n"
            . "  %nop = getelementptr inbounds i64, ptr %out, i64 %nj\n"
            . "  %lpi = ptrtoint ptr %lpx to i64\n"
            . "  store i64 %lpi, ptr %nop\n"
            . "  %nj1 = add i64 %nj, 1\n"
            . "  br label %nhead\n"
            . "ndone:\n"
            . "  %npos = call i64 @__mir_array_pos_prefix(ptr %arr)\n"
            . '  %cf = and i64 %fl, ' . (string)\Compile\MemoryAbi::SPREAD_BIND_FLAG_CHECK_NAMES . "\n"
            . "  %docheck = icmp ne i64 %cf, 0\n"
            . "  %want = add i64 %npos, %nsum\n"
            . "  %bad = icmp ne i64 %want, %cnt\n"
            . "  %isbad = and i1 %docheck, %bad\n"
            . "  br i1 %isbad, label %bk, label %bhead\n"
            . "bk:\n"
            . '  %bkp = getelementptr inbounds i64, ptr %d, i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_BK_NAMES . "\n"
            . "  %bkw = load i64, ptr %bkp\n"
            . "  %bkn = inttoptr i64 %bkw to ptr\n"
            . '  %bcp = getelementptr inbounds i64, ptr %d, i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_BK_COUNT . "\n"
            . "  %bkc = load i64, ptr %bcp\n"
            . '  %bkr = call i64 ' . $badkey . "(ptr %arr, i64 %npos, i64 %cnt, ptr %bkn, i64 %bkc, i64 %btline, ptr %btfile)\n"
            . "  unreachable\n"
            . "bhead:\n"
            . "  %np = phi i64 [ 0, %entry ], [ %npos, %ndone ]\n"
            . "  br label %head\n"
            . "head:\n"
            . "  %j = phi i64 [ 0, %bhead ], [ %j1, %next ]\n"
            . "  %acc = phi i64 [ 0, %bhead ], [ %acc1, %next ]\n"
            . "  %more = icmp ult i64 %j, %n\n"
            . "  br i1 %more, label %body, label %done\n"
            . "body:\n"
            . '  %ix0 = mul i64 %j, ' . (string)\Compile\MemoryAbi::SPREAD_BIND_SLOT_WORDS . "\n"
            . '  %ix = add i64 %ix0, ' . (string)$slot0 . "\n"
            . "  %ip = getelementptr inbounds i64, ptr %d, i64 %ix\n"
            . "  %info = load i64, ptr %ip\n"
            . "  %nmp2 = getelementptr inbounds i64, ptr %ip, i64 1\n"
            . "  %nmw2 = load i64, ptr %nmp2\n"
            . "  %ev = call i64 @__mir_array_value_at(ptr %arr, i64 %j)\n"
            . "  %op = getelementptr inbounds i64, ptr %out, i64 %j\n"
            . "  %real0 = icmp ugt i64 %cnt, %j\n"
            . "  %named0 = icmp ne i64 %nmw2, 0\n"
            . "  %named = and i1 %named0, %iskeyed\n"
            . "  br i1 %named, label %byname, label %pick\n"
            . "byname:\n"
            . "  %lpw = load i64, ptr %op\n"
            . "  %lpp = inttoptr i64 %lpw to ptr\n"
            . '  %hit2 = icmp ne ptr %lpp, ' . $miss . "\n"
            . "  %poshas = icmp ugt i64 %np, %j\n"
            . "  %nw = load i64, ptr %lpp\n"
            . "  %bn = select i1 %hit2, i64 %nw, i64 %ev\n"
            . "  %pk = select i1 %poshas, i64 %ev, i64 %bn\n"
            . "  %hasn = or i1 %poshas, %hit2\n"
            . "  br label %pick\n"
            . "pick:\n"
            . "  %w = phi i64 [ %ev, %body ], [ %pk, %byname ]\n"
            . "  %hitm = phi i1 [ false, %body ], [ %hit2, %byname ]\n"
            . "  %has = phi i1 [ %real0, %body ], [ %hasn, %byname ]\n"
            . "  %real = or i1 %real0, %hitm\n"
            . "  br i1 %real, label %dec, label %bind\n"
            . "dec:\n"
            . "  %dv = call i64 @__mir_elem_decode(ptr %arr, i64 %w)\n"
            . '  %drf = and i64 %info, ' . (string)\Compile\MemoryAbi::SPREAD_BIND_DEREF . "\n"
            . "  %isdr = icmp ne i64 %drf, 0\n"
            . "  br i1 %isdr, label %dr, label %kind\n"
            . "dr:\n"
            . "  %dd = call i64 @__manticore_deref(i64 %dv)\n"
            . "  br label %kind\n"
            . "kind:\n"
            . "  %v = phi i64 [ %dv, %dec ], [ %dd, %dr ]\n"
            . '  %k = and i64 %info, ' . (string)\Compile\MemoryAbi::SPREAD_BIND_KIND_MASK . "\n"
            . "  switch i64 %k, label %bind [\n"
            . '    i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_KIND_BOOL . ", label %kb\n"
            . '    i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_KIND_INT . ", label %ki\n"
            . '    i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_KIND_FLOAT . ", label %kfl\n"
            . '    i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_KIND_ENUM . ", label %ke\n"
            . '    i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_KIND_STRING . ", label %ks\n"
            . '    i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_KIND_CALLABLE . ", label %kc\n"
            . '    i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_KIND_PTR . ", label %kp\n"
            . "  ]\n"
            . "kb:\n  %rb = and i64 %v, 1\n  br label %bind\n"
            . 'ki:' . "\n  %ri = call i64 " . $coInt . '(i64 %v, ptr ' . $msgs . ")\n  br label %bind\n"
            . "kfl:\n  %rfd = call double @__manticore_tagged_to_double(i64 %v)\n  %rf = bitcast double %rfd to i64\n  br label %bind\n"
            . "ke:\n  %em = and i64 %v, " . $mask . "\n  %ep = inttoptr i64 %em to ptr\n"
            . '  %eg = getelementptr i8, ptr %ep, i64 ' . (string)\Compile\MemoryAbi::ENUM_ORDINAL_OFFSET . "\n"
            . "  %re = load i64, ptr %eg\n  br label %bind\n"
            . "ks:\n  %rs = call i64 @__manticore_cell_to_strw(i64 %v)\n  br label %bind\n"
            . "kc:\n  %ct = lshr i64 %v, 48\n  %cis = icmp eq i64 %ct, 65524\n  %cm = and i64 %v, " . $mask . "\n"
            . "  %rc = select i1 %cis, i64 %v, i64 %cm\n  br label %bind\n"
            . "kp:\n  %rp = and i64 %v, " . $mask . "\n"
            . '  %cc = lshr i64 %info, ' . (string)\Compile\MemoryAbi::SPREAD_BIND_CONFORM_SHIFT . "\n"
            . "  %hc = icmp ne i64 %cc, 0\n  br i1 %hc, label %kpc, label %bind\n"
            . "kpc:\n  %pp = inttoptr i64 %rp to ptr\n  call void @__mir_array_conform(ptr %pp, i64 %cc)\n  br label %bind\n"
            . "bind:\n"
            . "  %r = phi i64 [ 0, %pick ], [ %v, %kind ], [ %rb, %kb ], [ %ri, %ki ], [ %rf, %kfl ], [ %re, %ke ], [ %rs, %ks ], [ %rc, %kc ], [ %rp, %kp ], [ %rp, %kpc ]\n"
            . '  %rq = and i64 %info, ' . (string)\Compile\MemoryAbi::SPREAD_BIND_REQUIRED . "\n"
            . "  %isrq = icmp ne i64 %rq, 0\n"
            . "  %short = xor i1 %has, true\n"
            . "  %ace = and i1 %isrq, %short\n"
            . "  br i1 %ace, label %raise, label %next\n"
            . "raise:\n"
            . '  %mp = getelementptr inbounds i64, ptr %d, i64 ' . (string)\Compile\MemoryAbi::SPREAD_BIND_ACE_MSG . "\n"
            . "  %mw = load i64, ptr %mp\n"
            . '  call void ' . $raise . "(i64 %mw, i64 0)\n"
            . "  unreachable\n"
            . "next:\n"
            . '  %hd = and i64 %info, ' . (string)\Compile\MemoryAbi::SPREAD_BIND_HAS_DEFAULT . "\n"
            . "  %ishd = icmp ne i64 %hd, 0\n  %usedef = and i1 %short, %ishd\n"
            . "  %dfp = getelementptr inbounds i64, ptr %ip, i64 2\n  %dfw = load i64, ptr %dfp\n"
            . "  %fin = select i1 %usedef, i64 %dfw, i64 %r\n"
            . "  store i64 %fin, ptr %op\n"
            . "  %hb = zext i1 %has to i64\n"
            . "  %hs = shl i64 %hb, %j\n"
            . "  %acc1 = or i64 %acc, %hs\n"
            . "  %j1 = add i64 %j, 1\n"
            . "  br label %head\n"
            . "done:\n"
            . "  ret i64 %acc\n}\n\n";
        $this->dynamicMethodHelpers[$key] = $ir;
        return $sym;
    }

    /**
     * Argument nodes of the trampoline call being emitted whose words {@see trampBindPrepare}
     * already produced, and those words: {@see emitNode} answers such a node with its word.
     * Unlike {@see $preEvalNodes} they keep their ownership — an optional argument's word is
     * owned exactly as the ternary it stands for.
     * @var Node[]
     */
    private array $trampArgNodes = [];
    /** @var string[] */
    private array $trampArgRegs = [];

    private function trampArgIndex(Node $n): int
    {
        foreach ($this->trampArgNodes as $i => $p) {
            if ($p === $n) { return $i; }
        }
        return -1;
    }

    /**
     * A trampoline's call arguments decoded from its pack by the module's table-driven binder
     * ({@see trampBindHelper}) instead of one inline read per argument and one ternary per
     * optional one. Matches only the shape {@see TrampolineSynth::arms} writes — argument `j` is
     * `$a[j]`, or `$n > j ? $a[j] : \__mc_pdef_…()`, either maybe under the TypeCheck `Cast` —
     * bound by value. The binder runs all reads and factory calls where the first argument was
     * read, so a call where an argument that may throw while it is coerced (a `Cast`, or with
     * `$siteCoerces` any typed parameter) comes before an optional one keeps the inline form:
     * the factory would run before that throw — unless the callee's default is a constant
     * literal, whose factory has no effect either. Reads have none. Used only where it pays:
     * an optional argument, or enough required ones to outweigh the call.
     * Returns the binder IR (the words land in {@see $trampArgNodes}), or ''.
     * @param Node[] $args
     * @param array<int,bool> $mask by-ref mask, parameter index `$off + j`
     * @param Type[] $ptypes parameter types, index `$off + j`
     */
    private function trampBindPrepare(array $args, array $mask, int $off, array $ptypes, bool $siteCoerces, string $fnKey): string
    {
        $this->trampArgNodes = [];
        $this->trampArgRegs = [];
        // -O0 only: optimized, a bound trampoline with an omitted optional argument ran 25-30 % slower
        // called and 20-27 % inlined (the descriptor loop does not fold away); the inline reads do.
        if (\Manticore\CompileArgs::$optLevel !== '0') { return ''; }
        if (!$this->frame->isTrampoline || $args === [] || \count($args) > 62) { return ''; }
        $slots = [];
        $read0 = null;
        /** @var Node[] $hooked */
        $hooked = [];
        $coerced = false;
        $anyOpt = false;
        foreach ($args as $j => $arg) {
            if ($mask[$off + $j] ?? false) { return ''; }
            $a = $arg;
            $cast = $arg instanceof \Compile\Mir\Cast;
            if ($arg instanceof \Compile\Mir\Cast) { $a = $arg->operand; }
            if ($a->type->kind !== Type::KIND_CELL) { return ''; }
            $read = $a;
            $fn = '';
            if ($a instanceof \Compile\Mir\Ternary) {
                $c = $a->cond;
                $e = $a->else_;
                if ($a->then === null || !($c instanceof \Compile\Mir\Cmp) || $c->op !== '>'
                    || !($c->right instanceof \Compile\Mir\IntConst) || $c->right->value !== $j
                    || !($c->left instanceof \Compile\Mir\LoadLocal) || $c->left->name !== 'n'
                    || !($e instanceof Call) || $e->args !== [] || !\str_starts_with($e->function, '__mc_pdef_')
                    || $a->then->type->kind !== Type::KIND_CELL) { return ''; }
                $read = $a->then;
                $fn = $e->function;
                if ($coerced && !$this->isPureDefaultNode($this->sigs->paramDefaults[$fnKey][$off + $j] ?? null)) { return ''; }
                $anyOpt = true;
            }
            $pt = $ptypes[$off + $j] ?? null;
            if ($cast || ($siteCoerces && $pt !== null && $pt->kind !== Type::KIND_CELL && $pt->kind !== Type::KIND_UNKNOWN)) {
                $coerced = true;
            }
            $hooked[] = $a;
            if (!($read instanceof ArrayAccess_) || !($read->index instanceof \Compile\Mir\IntConst)
                || $read->index->value !== $j || !($read->array instanceof \Compile\Mir\LoadLocal)
                || $read->array->name !== 'a' || $read->type->kind !== Type::KIND_CELL) { return ''; }
            $at = $read->array->type;
            $info = 0;
            if ($fn !== '') { $info = $info | \Compile\MemoryAbi::TRAMP_BIND_OPTIONAL; }
            if ($this->elemMayBeRawHinted($at)) { $info = $info | \Compile\MemoryAbi::TRAMP_BIND_DECODE; }
            if ($this->rt->needsRefCells && $this->elemSlotMayHoldRef($at)) {
                $this->rt->needsTagged = true;
                $info = $info | \Compile\MemoryAbi::TRAMP_BIND_DEREF;
            }
            $site = 'i64 0';
            $fp = 'i64 0';
            if ($fn !== '') {
                $fp = 'i64 ptrtoint (ptr @manticore_' . $this->mangle($fn) . ' to i64)';
                $bs = \strrpos($fn, '\\');
                $push = $this->btPush($bs === false ? $fn : \substr($fn, $bs + 1), 0);
                if ($push !== '') {
                    if (\preg_match('/^  call void @__mir_bt_push_site\(ptr ([^\n]+)\)\n$/', $push, $mm) !== 1) { return ''; }
                    $site = 'i64 ptrtoint (ptr ' . $mm[1] . ' to i64)';
                }
            }
            $slots[] = 'i64 ' . (string)$info;
            $slots[] = $fp;
            $slots[] = $site;
            if ($read0 === null) { $read0 = $read; }
        }
        // A required read is three calls inline; the bound form costs a call, its check and a load each.
        if (!$anyOpt && \count($args) < 8) { return ''; }
        $fn = $this->trampBindHelper();
        $words = ['i64 ' . (string)\count($args)];
        foreach ($slots as $w) { $words[] = $w; }
        $init = '[' . (string)\count($words) . ' x i64] [' . \implode(', ', $words) . ']';
        $desc = $this->litTableSym('@.tpb.', $init);
        if ($desc[1]) {
            $this->litTableBodies .= $desc[0] . ' = private unnamed_addr constant ' . $init . ", align 8\n";
        }
        if (!($read0 instanceof ArrayAccess_)) { return ''; }
        $out = $this->emitNode($read0->array);
        $out .= $this->arrayBaseToPtr($read0->array->type);
        $arr = $this->lastValue;
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = alloca [' . (string)\count($args) . " x i64]\n";
        $out .= '  call void ' . $fn . '(ptr ' . $arr . ', ptr ' . $desc[0] . ', ptr ' . $buf . ")\n";
        foreach ($hooked as $j => $a) {
            $gp = $this->ssa->allocReg();
            $v = $this->ssa->allocReg();
            $out .= '  ' . $gp . ' = getelementptr inbounds i64, ptr ' . $buf . ', i64 ' . (string)$j . "\n";
            $out .= '  ' . $v . ' = load i64, ptr ' . $gp . "\n";
            $this->markCellOpaque($v);
            $this->trampArgNodes[] = $a;
            $this->trampArgRegs[] = $v;
        }
        return $out;
    }

    /** A default whose evaluation has no effect: a scalar literal or an array literal of them. */
    private function isPureDefaultNode(?Node $n): bool
    {
        if ($n === null) { return false; }
        if ($n instanceof ArrayLit) {
            foreach ($n->elements as $e) {
                if (!($e instanceof \Compile\Mir\ArrayElement_)) { return false; }
                if ($e->key !== null && !$this->isPureDefaultNode($e->key)) { return false; }
                if (!$this->isPureDefaultNode($e->value)) { return false; }
            }
            return true;
        }
        $k = $n->kind;
        return $k === Node::KIND_INT_CONST || $k === Node::KIND_FLOAT_CONST || $k === Node::KIND_STRING_CONST
            || $k === Node::KIND_BOOL_CONST || $k === Node::KIND_NULL_CONST;
    }

    /**
     * `void (ptr pack, ptr desc, ptr out)`, once per module: a trampoline's arguments read from
     * its pack as {@see trampBindPrepare}'s descriptor lists them, in order — element `j` by
     * int key (decoded by the buffer's hint, a reference seen through, as the `$a[j]` read
     * does), and for an optional one the pack lacks the parameter's `__mc_pdef_*` factory
     * value under its trace frame; a present optional element is retained, as the ternary's
     * borrowed arm is. Module-internal, like the spread binder.
     */
    private function trampBindHelper(): string
    {
        $sym = '@' . $this->mirHelperSym('__mc_tbind');
        if (isset($this->dynamicMethodHelpers['tbind'])) { return $sym; }
        $sw = (string)\Compile\MemoryAbi::TRAMP_BIND_SLOT_WORDS;
        $this->dynamicMethodHelpers['tbind'] = 'define internal void ' . $sym . "(ptr %arr, ptr %d, ptr %out) {\nentry:\n"
            . "  %n = load i64, ptr %d\n"
            . "  %isnull = icmp eq ptr %arr, null\n"
            . "  %safe = select i1 %isnull, ptr @__mir_zero_word, ptr %arr\n"
            . "  %phys = load i64, ptr %safe\n"
            . '  %fwp = getelementptr inbounds i8, ptr %safe, i64 ' . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n"
            . "  %fw = load i64, ptr %fwp\n"
            . '  %tsh = lshr i64 %fw, ' . (string)\Compile\MemoryAbi::ARRAY_TOMB_SHIFT . "\n"
            . '  %tm0 = and i64 %tsh, ' . (string)\Compile\MemoryAbi::ARRAY_TOMB_VALUE_MASK . "\n"
            . "  %tm = select i1 %isnull, i64 0, i64 %tm0\n"
            . "  %cnt = sub i64 %phys, %tm\n"
            . "  br label %head\n"
            . "head:\n"
            . "  %j = phi i64 [ 0, %entry ], [ %j1, %next ]\n"
            . "  %more = icmp ult i64 %j, %n\n"
            . "  br i1 %more, label %body, label %done\n"
            . "body:\n"
            . '  %ix0 = mul i64 %j, ' . $sw . "\n"
            . "  %ix = add i64 %ix0, 1\n"
            . "  %ip = getelementptr inbounds i64, ptr %d, i64 %ix\n"
            . "  %info = load i64, ptr %ip\n"
            . "  %op = getelementptr inbounds i64, ptr %out, i64 %j\n"
            . '  %of = and i64 %info, ' . (string)\Compile\MemoryAbi::TRAMP_BIND_OPTIONAL . "\n"
            . "  %isopt = icmp ne i64 %of, 0\n"
            . "  %present = icmp sgt i64 %cnt, %j\n"
            . "  %absent = xor i1 %present, true\n"
            . "  %usedef = and i1 %isopt, %absent\n"
            . "  br i1 %usedef, label %def, label %read\n"
            . "def:\n"
            . "  %fpp = getelementptr inbounds i64, ptr %ip, i64 1\n  %fpw = load i64, ptr %fpp\n  %fp = inttoptr i64 %fpw to ptr\n"
            . ($this->rt->needsBacktrace
                // The trace frame the factory call had ({@see btPush}); a module that queries no
                // trace pushes none and its descriptors carry no site.
                ? "  %stp = getelementptr inbounds i64, ptr %ip, i64 2\n  %stw = load i64, ptr %stp\n"
                    . "  %hasst = icmp ne i64 %stw, 0\n  br i1 %hasst, label %push, label %call\n"
                    . "push:\n  %st = inttoptr i64 %stw to ptr\n  call void @__mir_bt_push_site(ptr %st)\n  br label %call\n"
                    . "call:\n  %dv = call i64 %fp()\n  br i1 %hasst, label %pop, label %defst\n"
                    . "pop:\n  call void @__mir_bt_pop()\n  br label %defst\n"
                : "  %dv = call i64 %fp()\n  br label %defst\n")
            . "defst:\n  store i64 %dv, ptr %op\n  br label %next\n"
            . "read:\n"
            . "  %w0 = call i64 @__mir_array_get_int(ptr %arr, i64 %j)\n"
            . '  %df = and i64 %info, ' . (string)\Compile\MemoryAbi::TRAMP_BIND_DECODE . "\n"
            . "  %isdec = icmp ne i64 %df, 0\n  br i1 %isdec, label %dec, label %rf\n"
            . "dec:\n  %w1 = call i64 @__mir_elem_decode(ptr %arr, i64 %w0)\n  br label %rf\n"
            . "rf:\n  %w2 = phi i64 [ %w0, %read ], [ %w1, %dec ]\n"
            . '  %rff = and i64 %info, ' . (string)\Compile\MemoryAbi::TRAMP_BIND_DEREF . "\n"
            . "  %isrf = icmp ne i64 %rff, 0\n  br i1 %isrf, label %drf, label %own\n"
            . "drf:\n  %w3 = call i64 @__manticore_deref(i64 %w2)\n  br label %own\n"
            . "own:\n  %w = phi i64 [ %w2, %rf ], [ %w3, %drf ]\n  br i1 %isopt, label %ret, label %rdst\n"
            . "ret:\n  call void @__mir_cell_retain(i64 %w)\n  br label %rdst\n"
            . "rdst:\n  store i64 %w, ptr %op\n  br label %next\n"
            . "next:\n  %j1 = add i64 %j, 1\n  br label %head\n"
            . "done:\n  ret void\n}\n\n";
        return $sym;
    }

    /** Only a vec of a concrete element is certainly a list; a cell/erased vec may carry string keys. */
    private function spreadMayBeKeyed(?Type $t): bool
    {
        if ($t === null || !$t->isVec()) { return true; }
        // A mixed-key literal (`[5, 'q' => 7]`) types a CELL key: still a vec, keyed all the same.
        if ($t->key !== null && $t->key->kind !== Type::KIND_INT) { return true; }
        $e = $t->element;
        return $e === null || $e->kind === Type::KIND_CELL || $e->kind === Type::KIND_UNKNOWN;
    }
    /**
     * Look up each named parameter among the string keys of a spread array: per param the
     * (hit flag, value slot) pair, and the register holding the length of the positional run
     * (the int-keyed prefix: php refuses a positional entry after a named one).
     *
     * @param array<int,string> $names param index => name
     * @return array{0:string,1:array<int,array{0:string,1:string}>,2:string}
     */
    private function emitSpreadNameHits(string $arrReg, array $names, string $cnt): array
    {
        $out = '';
        $hit = [];
        foreach ($names as $k => $pn) {
            $lp = $this->ssa->allocReg();
            $out .= '  ' . $lp . ' = call ptr @__mir_array_lookup_str(ptr ' . $arrReg . ', ptr '
                  . $this->litStr($pn) . ", i64 0, i64 0)\n";
            $isHit = $this->ssa->allocReg();
            $out .= '  ' . $isHit . ' = icmp ne ptr ' . $lp . ', @' . \Compile\MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL . "\n";
            $hit[(int)$k] = [$isHit, $lp];
        }
        $npos = $this->ssa->allocReg();
        $out .= '  ' . $npos . ' = call i64 @__mir_array_pos_prefix(ptr ' . $arrReg . ")\n";
        return [$out, $hit, $npos];
    }

    /**
     * php's Error for an unpacked argument array the callee (no variadic) cannot bind: every
     * entry past the positional run must be a name hit. Otherwise the first string key naming
     * no parameter is "Unknown named parameter", and an int key after a named one is
     * "Cannot use positional argument after named argument during unpacking".
     *
     * @param array<int,array{0:string,1:string}> $hit
     * @param array<int,string> $names
     */
    private function emitSpreadUnknownNameCheck(string $arrReg, string $cnt, string $npos, array $hit, array $names): string
    {
        $out = '';
        $sum = '0';
        foreach ($hit as $h) {
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = zext i1 ' . $h[0] . " to i64\n";
            $a = $this->ssa->allocReg();
            $out .= '  ' . $a . ' = add i64 ' . $sum . ', ' . $z . "\n";
            $sum = $a;
        }
        $want = $this->ssa->allocReg();
        $out .= '  ' . $want . ' = add i64 ' . $npos . ', ' . $sum . "\n";
        $bad = $this->ssa->allocReg();
        $out .= '  ' . $bad . ' = icmp ne i64 ' . $want . ', ' . $cnt . "\n";
        $badL = $this->ssa->allocLabel('spread.badkey');
        $okL = $this->ssa->allocLabel('spread.keys.ok');
        $out .= '  br i1 ' . $bad . ', label %' . $badL . ', label %' . $okL . "\n" . $badL . ":\n";
        $tbl = $this->spreadNamesTable($names);
        $sym = $this->spreadBadKeyHelper();
        // A shared helper has no call site of its own: the module's source file, as raiseHelper does,
        // not the NUL file siteTraceArgs answers there.
        $inSite = $this->btLineOverride !== '' && $this->ssa === $this->btLineOverrideSsa;
        $site = !$inSite && $this->cellSinkFnOverride !== null
            ? 'i64 0, ptr ' . $this->strLitId($this->pool->intern($this->sourceFile))
            : $this->siteTraceArgs(0, $out);
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 ' . $sym . '(ptr ' . $arrReg . ', i64 ' . $npos . ', i64 ' . $cnt . ', ptr ' . $tbl
            . ', i64 ' . (string)\count($names) . ', ' . $site . ")\n  unreachable\n" . $okL . ":\n";
        return $out;
    }

    /**
     * `[N x ptr]` of a callee's parameter names, named by CONTENT so the same list
     * is one global per module and a split part's text does not depend on emission order.
     * @param array<int,string> $names
     */
    private function spreadNamesTable(array $names): string
    {
        $key = \implode("\x01", $names);
        $sym = '@.spn.' . \str_replace('-', 'n', (string)$this->fnvHash64($key)) . '.' . (string)\count($names) . '.' . (string)\strlen($key);
        $hk = 'spnames|' . $sym;
        if (!isset($this->dynamicMethodHelpers[$hk])) {
            $elems = [];
            foreach ($names as $nm) { $elems[] = 'ptr ' . $this->litStr((string)$nm); }
            $this->dynamicMethodHelpers[$hk] = $sym . ' = internal constant [' . (string)\count($names) . ' x ptr] ['
                . \implode(', ', $elems) . "], align 8\n\n";
        }
        return $sym;
    }

    /**
     * `i64 (ptr arr, i64 npos, i64 cnt, ptr names, i64 nnames, i64 btline, ptr btfile)`, once
     * per module: the cold half of {@see emitSpreadUnknownNameCheck}. Walks the keys past the
     * positional run; the first string key in no `names` entry raises "Unknown named parameter",
     * else the positional-after-named Error. Never returns normally.
     */
    private function spreadBadKeyHelper(): string
    {
        $key = '__mc_spread_badkey';
        $sym = '@' . $this->mirHelperSym($key);
        if (isset($this->dynamicMethodHelpers[$key])) { return $sym; }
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
        $this->useSiteTraceParams();
        $this->rt->needsStrcmp = true;

        $iSlot = $this->ssa->allocReg();
        $kSlot = $this->ssa->allocReg();
        $jSlot = $this->ssa->allocReg();
        $headL = $this->ssa->allocLabel('spread.badkey.head');
        $bodyL = $this->ssa->allocLabel('spread.badkey.body');
        $strL = $this->ssa->allocLabel('spread.badkey.str');
        $nextL = $this->ssa->allocLabel('spread.badkey.next');
        $unkL = $this->ssa->allocLabel('spread.badkey.unknown');
        $posL = $this->ssa->allocLabel('spread.badkey.pos');
        $jheadL = $this->ssa->allocLabel('spread.badkey.jhead');
        $jbodyL = $this->ssa->allocLabel('spread.badkey.jbody');
        $body = 'define hidden i64 ' . $sym . "(ptr %arr, i64 %npos, i64 %cnt, ptr %names, i64 %nn, i64 %btline, ptr %btfile) noinline cold {\nentry:\n";
        $body .= '  ' . $iSlot . " = alloca i64\n  " . $kSlot . " = alloca i64\n  " . $jSlot . " = alloca i64\n";
        $body .= '  store i64 %npos, ptr ' . $iSlot . "\n  br label %" . $headL . "\n" . $headL . ":\n";
        $i = $this->ssa->allocReg();
        $body .= '  ' . $i . ' = load i64, ptr ' . $iSlot . "\n";
        $more = $this->ssa->allocReg();
        $body .= '  ' . $more . ' = icmp slt i64 ' . $i . ', %cnt' . "\n";
        $body .= '  br i1 ' . $more . ', label %' . $bodyL . ', label %' . $posL . "\n" . $bodyL . ":\n";
        $kc = $this->ssa->allocReg();
        $body .= '  ' . $kc . ' = call i64 @__mir_array_key_cell_at(ptr %arr, i64 ' . $i . ")\n";
        $top = $this->ssa->allocReg();
        $body .= '  ' . $top . ' = lshr i64 ' . $kc . ", 48\n";
        $isStr = $this->ssa->allocReg();
        $body .= '  ' . $isStr . ' = icmp eq i64 ' . $top . ", 65524\n";
        $body .= '  br i1 ' . $isStr . ', label %' . $strL . ', label %' . $nextL . "\n" . $strL . ":\n";
        $kw = $this->ssa->allocReg();
        $body .= '  ' . $kw . ' = and i64 ' . $kc . ", 281474976710655\n";
        $body .= '  store i64 ' . $kw . ', ptr ' . $kSlot . "\n";
        $kp = $this->ssa->allocReg();
        $body .= '  ' . $kp . ' = inttoptr i64 ' . $kw . " to ptr\n";
        $body .= '  store i64 0, ptr ' . $jSlot . "\n  br label %" . $jheadL . "\n" . $jheadL . ":\n";
        $j = $this->ssa->allocReg();
        $body .= '  ' . $j . ' = load i64, ptr ' . $jSlot . "\n";
        $jm = $this->ssa->allocReg();
        $body .= '  ' . $jm . ' = icmp slt i64 ' . $j . ', %nn' . "\n";
        $body .= '  br i1 ' . $jm . ', label %' . $jbodyL . ', label %' . $unkL . "\n" . $jbodyL . ":\n";
        $pp = $this->ssa->allocReg();
        $body .= '  ' . $pp . ' = getelementptr inbounds ptr, ptr %names, i64 ' . $j . "\n";
        $np = $this->ssa->allocReg();
        $body .= '  ' . $np . ' = load ptr, ptr ' . $pp . "\n";
        $c = $this->ssa->allocReg();
        $body .= '  ' . $c . ' = call i32 @strcmp(ptr ' . $kp . ', ptr ' . $np . ")\n";
        $e = $this->ssa->allocReg();
        $body .= '  ' . $e . ' = icmp eq i32 ' . $c . ", 0\n";
        $j2 = $this->ssa->allocReg();
        $body .= '  ' . $j2 . ' = add i64 ' . $j . ", 1\n  store i64 " . $j2 . ', ptr ' . $jSlot . "\n";
        $body .= '  br i1 ' . $e . ', label %' . $nextL . ', label %' . $jheadL . "\n" . $nextL . ":\n";
        $i2 = $this->ssa->allocReg();
        $body .= '  ' . $i2 . ' = add i64 ' . $i . ", 1\n  store i64 " . $i2 . ', ptr ' . $iSlot . "\n  br label %" . $headL . "\n";
        $body .= $unkL . ":\n";
        $kn = '__mc_spread_key';
        $this->locals->slots[$kn] = $kSlot;
        $body .= $this->emitNode(new Call('__mir_throw_error', [
            new \Compile\Mir\Concat(new \Compile\Mir\StringConst('Unknown named parameter $', Type::string_()),
                new \Compile\Mir\LoadLocal($kn, Type::string_())),
        ], Type::cell()));
        $body .= $this->coerceToI64();
        $body .= '  ret i64 ' . $this->lastValue . "\n" . $posL . ":\n";
        $body .= $this->emitNode(new Call('__mir_throw_error', [
            new \Compile\Mir\StringConst('Cannot use positional argument after named argument during unpacking', Type::string_()),
        ], Type::cell()));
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
        $this->cellProv = $oldCellProv;
        $this->cellSinkOrd = $oldCellSinkOrd;
        $this->cellSinkFnOverride = $oldCellSinkFn;
        $this->btLineOverride = $oldBtLine;
        $this->btFileOverride = $oldBtFile;
        $this->btLineOverrideSsa = $oldBtSsa;
        return $sym;
    }

    /** i1 in `lastValue`: is the string at word `$kw` one of `$names`? @param string[] $names */
    private function strIsOneOfIr(string $kw, array $names): string
    {
        $this->rt->needsStrcmp = true;
        $kp = $this->ssa->allocReg();
        $out = '  ' . $kp . ' = inttoptr i64 ' . $kw . " to ptr\n";
        $any = 'false';
        foreach ($names as $nm) {
            $c = $this->ssa->allocReg();
            $out .= '  ' . $c . ' = call i32 @strcmp(ptr ' . $kp . ', ptr ' . $this->litStr((string)$nm) . ")\n";
            $e = $this->ssa->allocReg();
            $out .= '  ' . $e . ' = icmp eq i32 ' . $c . ", 0\n";
            $o = $this->ssa->allocReg();
            $out .= '  ' . $o . ' = or i1 ' . $any . ', ' . $e . "\n";
            $any = $o;
        }
        $this->lastValue = $any;
        $this->lastValueType = 'i1';
        return $out;
    }

    /**
     * An OMITTED argument's default, in the representation its PARAMETER
     * takes: boxed when the callee reads it as a cell (a `?int`/`mixed` param,
     * or a tagged one). Emitted bare, `?int $end = null` reached the callee as
     * a raw `0` — the float 0.0 of a cell, never null — once a call that
     * lowering had not already padded took this path (`[$o, 'm']()`, a method
     * table): php-cs-fixer's Tokens::findGivenKind then scanned nothing.
     */
    private function emitParamDefault(Node $def, ?Type $pt, bool $tagged): string
    {
        $out = $this->emitNode($def);
        $dk = $def->type->kind;
        if (($tagged || ($pt !== null && $pt->kind === Type::KIND_CELL))
            && $dk !== Type::KIND_CELL && $dk !== Type::KIND_UNKNOWN) {
            $out .= $this->boxToCell($def->type, $def);
        }
        $out .= $this->coerceToI64();
        return $out;
    }

    private function emitDefaultArgPad(string $fnKey, int $firstMissingIdx, bool $haveArgs): string
    {
        $this->lastPadArgs = '';
        $this->lastPadDrops = '';
        $ptypes = $this->sigs->paramTypes[$fnKey] ?? [];
        $pcount = \count($ptypes);
        if ($firstMissingIdx >= $pcount) { return ''; }
        $pdefs = $this->sigs->paramDefaults[$fnKey] ?? [];
        $refs = $this->sigs->refParams[$fnKey] ?? [];
        $tmask = $this->sigs->taggedParams[$fnKey] ?? [];
        $out = '';
        $pi = $firstMissingIdx;
        while ($pi < $pcount) {
            $sep = ($haveArgs || $this->lastPadArgs !== '') ? ', ' : '';
            $def = $pdefs[$pi] ?? null;
            if ($refs[$pi] ?? false) {
                // A BY-REF param the call omitted still needs an ADDRESS. The
                // callee writes through it unconditionally — a `#[RefOut]` one
                // is defined as doing exactly that — so handing it the default
                // VALUE gives it `0` as a pointer, or worse, whatever the ABI
                // slot happened to hold. Back it with a throwaway stack slot
                // seeded with the default, the same treatment an omitted default
                // gets when the call site does supply the trailing arguments.
                $tmp = $this->ssa->allocReg();
                $out .= '  ' . $tmp . " = alloca i64\n";
                if ($def !== null) {
                    $out .= $this->emitParamDefault($def, $ptypes[$pi], $tmask[$pi] ?? false);
                    $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $tmp . "\n";
                } else {
                    $out .= '  store i64 0, ptr ' . $tmp . "\n";
                }
                $addr = $this->ssa->allocReg();
                $out .= '  ' . $addr . ' = ptrtoint ptr ' . $tmp . " to i64\n";
                $this->lastPadArgs .= $sep . 'i64 ' . $addr;
                $this->lastPadDrops .= $this->omittedRefSlotDrop($tmp, $ptypes[$pi],
                    ($this->sigs->arrayHintedParams[$fnKey][$pi] ?? false));
                $pi = $pi + 1;
                continue;
            }
            if ($def !== null) {
                $out .= $this->emitParamDefault($def, $ptypes[$pi], $tmask[$pi] ?? false);
                $this->lastPadArgs .= $sep . 'i64 ' . $this->lastValue;
            } else {
                // A required, non-variadic parameter the call left out: php's ArgumentCountError.
                if (!($this->sigs->variadicParams[$fnKey][$pi] ?? false)) {
                    $out .= $this->emitNode(new Call('__mir_throw_argcount_error', [
                        new \Compile\Mir\StringConst('Too few arguments to function '
                            . $this->fnDisplayName($fnKey) . '()', Type::string_()),
                    ], Type::cell()));
                }
                $this->lastPadArgs .= $sep . 'i64 0';
            }
            $pi = $pi + 1;
        }
        return $out;
    }

    /**
     * The post-call release of a throwaway slot backing an OMITTED by-ref
     * default. The slot is the argument's only owner: it held the default, and
     * the callee's write through it released that and left its own +1 there —
     * the `$matches` of every `preg_match($re, $s)` — which php discards with
     * the temporary. `$pt` is the callee's declared type: what it wrote.
     */
    private function omittedRefSlotDrop(string $slot, Type $pt, bool $arrayHinted = false): string
    {
        $flavor = $this->isClosureValueType($pt) ? 'closure' : $this->discardReleaseFlavor($pt);
        // A bare `array` / `?array` parameter erases to UNKNOWN, which names no
        // flavor, but it rides RAW: the slot holds an array pointer, the empty
        // singleton or NULL. `Preg::match($re, $s)` — cs-fixer's wrapper —
        // left every matches array its preg_match wrote there behind.
        if ($flavor === '' && $arrayHinted && $pt->kind === Type::KIND_UNKNOWN) { $flavor = 'vec'; }
        if ($flavor === '') { return ''; }
        $v = $this->ssa->allocReg();
        return '  ' . $v . ' = load i64, ptr ' . $slot . "\n" . $this->rcReleaseReg($v, $flavor);
    }

    /**
     * Back a by-ref param fed a non-lvalue — an OMITTED default the lowering
     * filled in reaches the call as the default expr — with a throwaway slot
     * seeded with that value, leaving its address in `lastValue`. The callee
     * writes through it unconditionally; php discards what it wrote. The
     * release of that write, when the site owns it, lands in
     * {@see $lastRefSlotDrop} for the caller to emit after the call.
     */
    /**
     * A throwaway slot backing a by-ref argument that is not an lvalue owns its
     * seed, since the callee releases whatever it replaces
     * ({@see EmitLlvmLocals::refParamOverwriteIr}). A fresh producer already is
     * a +1; a BORROWED read (a property off an erased receiver) takes one here,
     * or the callee's release would free the owner's value. `lastValue` is kept.
     */
    private function ownRefSeed(Node $a, string $val): string
    {
        if ($this->freshRcArgFlavor($a) !== '' || $this->isFreshStringTemp($a)) { return ''; }
        $flavor = $this->discardReleaseFlavor($a->type);
        if ($flavor === '' || $val === '0') { return ''; }
        $keep = $this->lastValue;
        $keepT = $this->lastValueType;
        $out = $this->rcRetainReg($val, $flavor);
        $this->lastValue = $keep;
        $this->lastValueType = $keepT;
        return $out;
    }

    private function emitRefValueSlot(Node $a, ?Type $pt, int $srcArgc, int $ai, bool $arrayHinted = false,
                                      string $fnKey = '', int $pidx = -1): string
    {
        // An omitted default bound to a by-ref param the callee's closure
        // captures by reference: the closure outlives this call, so the slot is
        // a heap REF box the capture can hold a count on, not a stack word
        // (symfony `resolveServices($v)` → `doResolveServices($v, &$inline = [])`
        // → a generator `use (&$inline)` read the dead frame).
        $boxed = $fnKey !== '' && $pt !== null && ($this->escapingRefParams[$fnKey][$pidx] ?? false)
            && $a->kind !== Node::KIND_PROPERTY_ACCESS && $this->isOmittedDefaultArg($srcArgc, $ai, $a);
        if ($boxed) {
            $out = $this->emitNode($a);
            $out .= $this->boxOmittedDefault($a, $pt, $srcArgc, $ai, $arrayHinted);
            $out .= $this->coerceToI64();
            $out .= $this->ownRefSeed($a, $this->lastValue);
            $box = $this->ssa->allocReg();
            $out .= '  ' . $box . ' = call ptr @__mir_ref_new(i64 ' . $this->lastValue . ")\n";
            $addr = $this->ssa->allocReg();
            $out .= '  ' . $addr . ' = ptrtoint ptr ' . $box . " to i64\n";
            $this->lastRefSlotDrop = $this->refBoxUnrefIr($box,
                $this->isClosureValueType($pt) ? 'closure' : $this->discardReleaseFlavor($pt));
            $this->lastValue = $addr;
            $this->lastValueType = 'i64';
            return $out;
        }
        $tmp = $this->ssa->allocReg();
        $out = '  ' . $tmp . " = alloca i64\n";
        $out .= $this->emitNode($a);
        $out .= $this->boxOmittedDefault($a, $pt, $srcArgc, $ai, $arrayHinted);
        $out .= $this->coerceToI64();
        // An array property read through a receiver with NO static slot (`sort($o->j)`
        // on a `mixed $o`, or on a `K|H` union local) is not addressable, so it
        // lands here — and the callee's sort went into this scratch word and was
        // thrown away. Seed the raw buffer instead and, after the call, write what
        // the callee left back through the class_id property writer, the path every
        // in-place builtin takes ({@see EmitLlvmBuiltins::vecWriteBack}).
        // A CELL read (erased receiver) is a borrowed box: it takes a count for the
        // callee to release and gives it back afterwards. A RAW read (union
        // receiver) hands the slot's own reference to the callee and the writer
        // overwrites the slot with whatever the callee left — ownership moves out
        // and back, nothing to retain.
        $erasedProp = $a->kind === Node::KIND_PROPERTY_ACCESS
            && $a->object->kind === Node::KIND_LOAD_LOCAL
            && ($arrayHinted || ($pt !== null && $pt->isArray()))
            && $this->propertyOffsetOrNull($a->object, $a->property) === null
            && $this->fixedPropertyHolders($a->property) !== [];
        $seedIsCell = $erasedProp && $a->type->kind === Type::KIND_CELL;
        // Any OTHER property kind read off an erased receiver arrives as a cell
        // too, and the callee reads the slot as the raw string / object / scalar
        // its parameter declares: hand it the unboxed value (owning a reference
        // the callee releases on overwrite) and write what it leaves back through
        // the class_id writer, which drops the slot's old reference.
        $erasedScalar = !$erasedProp && $pt !== null
            && $a->kind === Node::KIND_PROPERTY_ACCESS
            && $a->type->kind === Type::KIND_CELL
            && $a->object->kind === Node::KIND_LOAD_LOCAL
            && \in_array($pt->kind, [Type::KIND_STRING, Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_BOOL, Type::KIND_OBJ, Type::KIND_UNION, Type::KIND_CELL], true)
            && $this->propertyOffsetOrNull($a->object, $a->property) === null
            && $this->fixedPropertyHolders($a->property) !== [];
        if ($erasedScalar) {
            $out .= $this->unboxCellToType($pt);
            $out .= $this->coerceToI64();
            $fl = $this->discardReleaseFlavor($pt);
            if ($fl !== '') { $out .= $this->rcRetainReg($this->lastValue, $fl); }
        } elseif (!$erasedProp || $seedIsCell) {
            $out .= $this->ownRefSeed($a, $this->lastValue);
            if ($erasedProp && $this->own->hookFreshRead($a)) {
                // a fresh read (a typed slot's cellified copy) is the temp's own count: the seed takes one more, as a
                // borrowed read's does, because the write-back below gives one back
                $keep = $this->lastValue;
                $keepT = $this->lastValueType;
                $out .= $this->rcRetainReg($keep, 'cell');
                $this->lastValue = $keep;
                $this->lastValueType = $keepT;
            }
        }
        $seedCell = $this->lastValue;
        if ($seedIsCell) {
            $out .= $this->unboxCellToType(Type::vec(Type::unknown()));
            $out .= $this->coerceToI64();
        }
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $tmp . "\n";
        $addr = $this->ssa->allocReg();
        $out .= '  ' . $addr . ' = ptrtoint ptr ' . $tmp . " to i64\n";
        $this->lastRefSlotDrop = ($pt !== null && $this->isOmittedDefaultArg($srcArgc, $ai, $a))
            ? $this->omittedRefSlotDrop($tmp, $pt, $arrayHinted) : '';
        if ($erasedScalar) {
            $this->rt->needsTagged = true;
            $wb = $this->emitObjPtrOf($a->object);
            $objp = $this->lastValue;
            $nv = $this->ssa->allocReg();
            $wb .= '  ' . $nv . ' = load i64, ptr ' . $tmp . "\n";
            $this->lastValue = $nv;
            $this->lastValueType = 'i64';
            if ($pt->kind === Type::KIND_FLOAT) {
                $dv = $this->ssa->allocReg();
                $wb .= '  ' . $dv . ' = bitcast i64 ' . $nv . " to double\n";
                $this->lastValue = $dv;
                $this->lastValueType = 'double';
            }
            $wb .= $this->boxToCell($pt);
            // The temp holds its own count, so a cell slot gives its old value back (`$dropBoxed`); not for a
            // refcounted type the seed took no count on.
            $ownsTemp = $fl !== '' || \in_array($pt->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_BOOL], true);
            $wb .= '  call void ' . $this->cellPropertyWriteHelper($a->property, '', true, false, false, $ownsTemp)
                 . '(ptr ' . $objp . ', i64 ' . $this->lastValue . ")\n";
            $this->lastRefSlotDrop .= $wb;
        }
        if ($erasedProp) {
            $this->rt->needsTagged = true;
            $wb =$this->emitObjPtrOf($a->object);
            $objp = $this->lastValue;
            $nv = $this->ssa->allocReg();
            $wb .= '  ' . $nv . ' = load i64, ptr ' . $tmp . "\n";
            $np = $this->ssa->allocReg();
            $wb .= '  ' . $np . ' = inttoptr i64 ' . $nv . " to ptr\n";
            $cv = $this->ssa->allocReg();
            $wb .= '  ' . $cv . ' = call i64 @__manticore_box_array(ptr ' . $np . ")\n";
            $wb .= '  call void ' . $this->cellPropertyWriteHelper($a->property, '', $seedIsCell)
                 . '(ptr ' . $objp . ', i64 ' . $cv . ")\n";
            if ($seedIsCell) { $wb .= $this->rcReleaseReg($seedCell, 'cell'); }
            $this->lastRefSlotDrop .= $wb;
        }
        $this->lastValue = $addr;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** An omitted default (`mixed &$v = null`; not a closure call, whose param type is hint-only) fills a CELL param's slot: the callee reads it as a tagged word, so a raw constant is boxed. */
    private function boxOmittedDefault(Node $a, ?Type $pt, int $srcArgc = -1, int $ai = -1, bool $arrayHinted = false): string
    {
        if ($a->kind !== Node::KIND_NULL_CONST || $pt !== null && $pt->isNumericCell() || $arrayHinted || $pt === null || $pt->kind !== Type::KIND_CELL || $a->type->kind === Type::KIND_CELL || $a->type->isArray()) { return ''; }
        if ($srcArgc < 0 || !$this->isOmittedDefaultArg($srcArgc, $ai, $a)) { return ''; }
        return $this->boxToCell($a->type);
    }

    /** Give back one count on REF box `$box`; the last holder drops its value by `$flavor` and frees it. */
    private function refBoxUnrefIr(string $box, string $flavor): string
    {
        $last = $this->ssa->allocReg();
        $out = '  ' . $last . ' = call i1 @__mir_ref_unref(ptr ' . $box . ")\n";
        $dropL = $this->ssa->allocLabel('refpad.drop');
        $doneL = $this->ssa->allocLabel('refpad.done');
        $out .= '  br i1 ' . $last . ', label %' . $dropL . ', label %' . $doneL . "\n";
        $out .= $dropL . ":\n";
        if ($flavor !== '') {
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = load i64, ptr ' . $box . "\n";
            $out .= $this->rcReleaseReg($v, $flavor);
        }
        $out .= '  call void @__mir_ref_free(ptr ' . $box . ")\n";
        $out .= '  br label %' . $doneL . "\n";
        return $out . $doneL . ":\n";
    }

    /**
     * Whether by-ref arg `$ai` is a default the lowering filled in — past what
     * the source wrote (`$srcArgc`), or a constant a named-argument call left
     * in a gap. Only then does the call site own what its slot ends up
     * holding; a written non-lvalue may be a BORROW the callee never replaced.
     */
    private function isOmittedDefaultArg(int $srcArgc, int $ai, Node $a): bool
    {
        if ($srcArgc >= 0 && $ai >= $srcArgc) { return true; }
        $k = $a->kind;
        return $k === Node::KIND_ARRAY_LIT || $k === Node::KIND_NULL_CONST
            || $k === Node::KIND_INT_CONST || $k === Node::KIND_FLOAT_CONST
            || $k === Node::KIND_BOOL_CONST || $k === Node::KIND_STRING_CONST;
    }

    private function emitByRefArg(Node $a): string
    {
        $addr = $this->byRefAddrOf($a);
        if ($addr !== null) { return $addr; }
        // Not an lvalue — an OMITTED default (`?array &$m = null` called without
        // it) arrives as the filled default expr. Back it with a throwaway slot,
        // as {@see emitCall} does: answering '' left the previous argument's
        // register as the "address", and the callee wrote through it
        // (php-cs-fixer's `Preg::match($re, $s)` stored its matches at 0).
        $tmp = $this->ssa->allocReg();
        $out = '  ' . $tmp . " = alloca i64\n";
        $out .= $this->emitNode($a);
        $out .= $this->coerceToI64();
        $out .= $this->ownRefSeed($a, $this->lastValue);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $tmp . "\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = ptrtoint ptr ' . $tmp . " to i64\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * One `#[\Deprecated]` / `#[\NoDiscard]` diagnostic, byte-identical to what
     * php's CLI prints with display_errors=STDOUT and html_errors=Off:
     *
     *     "\n<Level>: <body> in <file> on line <N>\n"
     *
     * Message, file and line are all compile-time constants, so the whole line
     * is ONE interned literal and one funnel call — no runtime formatting, and
     * it dead-strips with the call if the call goes away.
     *
     * Through the output funnel, like `echo`, for two reasons: it interleaves
     * correctly with program output (a `dprintf(2, …)` looks right in isolation
     * and lands in the wrong place the moment a program mixes the two), and
     * `ob_start()` captures it — which is what php does with display_errors set
     * to STDOUT.
     */
    private function emitDiagnosticLine(string $level, string $body, int $line): string
    {
        $text = "\n" . $level . ': ' . $body . ' in ' . $this->sourceFile
              . ' on line ' . (string)$line . "\n";
        return $this->emitOutLit($text);
    }

    /** The `#[\Deprecated]` line for a free function call, or ''. */
    private function deprecatedFnDiag(Call $n): string
    {
        $msg = $this->deprecatedFns[$n->function] ?? '';
        if ($msg === '') { return ''; }
        return $this->emitDiagnosticLine('Deprecated', $msg, $n->line);
    }

    /**
     * Emit a by-value ARGUMENT. A literal argument owns its ARRAY elements and
     * its own release is buffer-only ({@see EmitLlvm::freshRcArgFlavor}), so
     * they are collected for the same post-call release the literal gets
     * ({@see EmitLlvmBuiltins::$litElemDropRegs}); `$paramType` is what the
     * CALLEE declared — the element release is a transfer to it, and only a
     * callee that CO-OWNS the elements can take one.
     *
     * Every call shape goes through here. Only the free-function one did, so
     * `$tok->equalsAny([[T_STRING, 'get'], [T_STRING, 'set']])` leaked both
     * inner arrays per call — 1750 a file in php-cs-fixer's BraceTransformer.
     *
     * `$collect` false is an argument BOXED to a cell: the rebuild takes the
     * literal's element references itself ({@see litOwnsArrayElems}), and the
     * flag must not leak in from an enclosing literal argument either.
     */
    private function emitArgCollectingLitElems(Node $a, ?Type $paramType, bool $collect = true): string
    {
        $wasCollect = $this->litElemCollect;
        $wasCalleeElem = $this->litElemCalleeElem;
        $this->litElemCollect = $collect && $a->kind === Node::KIND_ARRAY_LIT;
        $this->litElemCalleeElem = ($paramType !== null && $paramType->isArray()) ? $paramType->element : null;
        $out = ($paramType !== null && $paramType->kind === Type::KIND_FLOAT) ? $this->emitNodeFloatSink($a) : $this->emitNode($a);
        $this->litElemCollect = $wasCollect;
        $this->litElemCalleeElem = $wasCalleeElem;
        // A variadic pack is a literal of the written args; cell (mixed) args make it
        // a vec[cell] bound to a typed `int ...$m`. Rebuild it at the de-cellify
        // boundary (MOVING the values, dropping the bare cell buffer), then retype the
        // node so the post-call release is the typed vec's.
        if ($collect && $a instanceof ArrayLit && $paramType !== null
            && $this->needsDeCellify($paramType, $a->type)) {
            $out .= $this->coerceToPtr();
            $src = $this->lastValue;
            $out .= $this->emitCellArrayToTyped($paramType);
            $out .= '  call void @__mir_array_release_buf(ptr ' . $src . ")\n";
            $a->type = $paramType;
        } elseif ($collect && $paramType !== null && !$paramType->hasShape() && !$a->type->hasShape()
            && ($this->needsDeCellify($paramType, $a->type) || $this->trampCellArrayArg($a, $paramType))) {
            // A cell-element array handed to a concrete-element param: a local
            // whose whole stores disagree (#376, #384), or an owned temp such as
            // a generic call's cell-floored result (#724). The callee reads raw
            // words, so it gets a co-owning typed copy; the copy is the call's
            // own temp and goes after the call. An owned source is given back
            // now, as the store boundary does ({@see decellifyFromTemp}), and is
            // no longer the caller's to release.
            if ($a->type->kind === Type::KIND_CELL) {
                // the trampoline's pack element: the array behind the tag
                $out .= $this->coerceToI64();
                $w = $this->ssa->allocReg();
                $out .= '  ' . $w . ' = and i64 ' . $this->lastValue . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                $this->lastValue = $w;
            }
            $out .= $this->coerceToPtr();
            $src = $this->lastValue;
            $srcFlavor = $this->cellifySourceFlavor($a);
            $this->unboxArgCtx = $this->claimArgHeads[\spl_object_id($a)] ?? '';
            $out .= $this->emitCellArrayToTyped($paramType, true);
            $this->unboxArgCtx = '';
            $out .= $this->coerceToI64();
            $copy = $this->lastValue;
            $out .= $this->decellifyFromTemp($src, $srcFlavor);
            if ($srcFlavor !== '') { $this->decellifiedArgTemps[\spl_object_id($a)] = $a; }
            $this->lastValue = $copy;
            $this->lastValueType = 'i64';
            $this->litElemDropRegs[] = $copy;
            $this->litElemDropFlavors[] = '!' . $this->discardReleaseFlavor($paramType);
        } elseif ($paramType !== null && $this->enumOrdinalsIntoErased($a->type, $paramType)
            && $a->type->element !== null && $this->isEnumType($a->type->element)
            && ($collect || $this->cellifySourceFlavor($a) !== '')) {
            // Enum ordinals into a bare-`array` param (#513): the callee reads by
            // the buffer's hint and an ordinal has none, so it gets a rebuild with
            // each ordinal resolved to its singleton. An owned temp is consumed by
            // the rebuild and the arg's own post-call release then drops the
            // rebuild; a borrowed source keeps its owner, so the rebuild is the
            // call's own temp and goes after the call.
            // Direct elements only: a NESTED rebuild co-owns fresh inner copies that
            // a literal arg's buffer-only post-call release would leak.
            $owned = $this->cellifySourceFlavor($a) !== '';
            $out .= $this->rebuildEnumOrdinals($a);
            if (!$owned) {
                $this->litElemDropRegs[] = $this->lastValue;
                $this->litElemDropFlavors[] = '!' . $this->discardReleaseFlavor(Type::vec(Type::cell()));
            }
        }
        // An int/bool arg to a declared `float` param converts numerically
        // (sitofp) — else the integer bits bitcast through the i64 ABI carrier
        // and the callee reads a garbage double. Every call path (function,
        // ctor, static, method) funnels its by-value args through here.
        if ($paramType !== null && $paramType->kind === Type::KIND_FLOAT
            && ($a->type->kind === Type::KIND_INT || $a->type->kind === Type::KIND_BOOL)
            && $this->lastValueType !== 'double') {
            $out .= $this->coerceToI64();
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = sitofp i64 ' . $this->lastValue . " to double\n";
            $this->lastValue = $d;
            $this->lastValueType = 'double';
        }
        return $out;
    }

    /**
     * A trampoline's argument — an element of its `mixed[]` pack, so a cell — bound to a parameter with a concrete
     * element claim. The call-site scan does not floor the parameter to cells for it
     * ({@see InferTypes::callArgElemsAt}), so the call hands the callee a typed copy decoded by the buffer's own
     * hint, the boundary a cell-element array at a concrete parameter takes; the caller's buffer is left alone.
     */
    private function trampCellArrayArg(Node $a, Type $paramType): bool
    {
        return $this->frame->isTrampoline && $a->type->kind === Type::KIND_CELL
            && $this->needsDeCellify($paramType, Type::vec(Type::cell()));
    }

    /**
     * Move the element drops collected since `$mark` onto a call's post-call
     * release list — or discard them when the literal itself is not released
     * there (`$released` false): its elements then stay owned by the buffer.
     * In ELEMENT order — php destroys an array's elements first to last.
     *
     * `$outer` is the literal's own register. The release hands the elements
     * back only while the literal's buffer DIES in the call: a callee that kept
     * it (`$this->rows = $r`) holds the elements through that buffer, and its
     * own release walks them later, so giving them back here freed rows the
     * property still listed. The drops go ahead of the literal's release (its
     * rc is read first) behind a `sole:` flavor ({@see EmitLlvmMemory::rcReleaseReg}).
     * @param string[] $regs
     * @param string[] $flavs
     */
    private function takeLitElemDrops(int $mark, bool $released, array &$regs, array &$flavs, string $outer = ''): void
    {
        $n = \count($this->litElemDropRegs);
        // A `!` flavor is an argument's de-cellify copy, not a literal element:
        // the call owns it outright, so it goes whether or not the literal does.
        for ($i = $mark; $i < $n; $i++) {
            $f = $this->litElemDropFlavors[$i];
            if (!\str_starts_with($f, '!')) { continue; }
            $regs[] = $this->litElemDropRegs[$i];
            $flavs[] = \substr($f, 1);
        }
        if ($released) {
            $at = -1;
            if ($outer !== '') {
                for ($j = \count($regs) - 1; $j >= 0; $j--) {
                    if ($regs[$j] === $outer) { $at = $j; break; }
                }
                if ($at >= 0 && \str_ends_with($flavs[$at], 'own')) { $at = -1; }
            }
            $addR = [];
            $addF = [];
            for ($i = $mark; $i < $n; $i++) {
                if (\str_starts_with($this->litElemDropFlavors[$i], '!')) { continue; }
                $addR[] = $this->litElemDropRegs[$i];
                $addF[] = $at >= 0 ? 'sole:' . $outer . ':' . $this->litElemDropFlavors[$i] : $this->litElemDropFlavors[$i];
            }
            if ($at >= 0) {
                \array_splice($regs, $at, 0, $addR);
                \array_splice($flavs, $at, 0, $addF);
            } else {
                foreach ($addR as $k => $r) { $regs[] = $r; $flavs[] = $addF[$k]; }
            }
        }
        while (\count($this->litElemDropRegs) > $mark) {
            \array_pop($this->litElemDropRegs);
            \array_pop($this->litElemDropFlavors);
        }
    }

    /**
     * Forget the literal-element drops a CONDITIONAL arm registered: the elements'
     * registers are defined in that arm only, so a call after the join must not
     * name them. They stay owned by the arm's buffer.
     */
    private function dropArmLitElems(int $mark): void
    {
        while (\count($this->litElemDropRegs) > $mark) {
            \array_pop($this->litElemDropRegs);
            \array_pop($this->litElemDropFlavors);
        }
    }

    private function emitCall(Call $n): string
    {
        $c = $n;
        $surplus = $this->internalSurplusArgs($n);
        if ($surplus !== '') {
            return $surplus . $this->emitCallUnguarded($n);
        }
        if (\str_starts_with($c->function, '__mc_fuse_ds') && \count($c->args) > 0
            && $c->args[0]->kind === Node::KIND_LOAD_LOCAL && $c->args[0]->type->kind === Type::KIND_OBJ) {
            // A fused Ds callback method (`$m->reduce(fn …)`) stands in for a method call on its receiver.
            $m = \preg_replace('/^__mc_fuse_ds(.*)_[0-9]+$/', '$1', $c->function);
            $z0 = $this->emitNode($c->args[0]) . $this->coerceToI64();
            $z = $this->ssa->allocReg();
            $z0 .= '  ' . $z . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
            return $z0 . $this->emitThrowIf($z, 'Error', 'Call to a member function ' . $m . '() on null')
                . $this->emitCallUnguarded($n);
        }
        return $this->emitCallUnguarded($n);
    }

    /**
     * An internal function called with more arguments than it declares: php
     * throws ArgumentCountError, a user function just drops the surplus. Only
     * php-visible global names (no `__` helper prefix, no namespace) without a
     * variadic. The arguments still run first, as php evaluates them before
     * the count check; the call after the throw is never reached. Relies on the
     * stdlib and prelude declaring every parameter php does.
     */
    private function internalSurplusArgs(Call $c): string
    {
        $name = $c->function;
        if ($c === $this->builtinDeclined || isset($this->userFnNames[$name]) || isset($this->countReadInlineNames[\strtolower($name)])
            || \str_starts_with($name, '__') || \str_contains($name, '\\')) { return ''; }
        foreach ($c->args as $a) {
            if ($a->kind === Node::KIND_SPREAD) { return ''; }
        }
        $argc = \count($c->args);
        if (isset($this->sigs->paramTypes[$name])) {
            $tot = \count($this->sigs->paramTypes[$name]);
            if ($argc <= $tot || \in_array(true, $this->sigs->variadicParams[$name] ?? [], true)) { return ''; }
            $req = 0;
            foreach ($this->sigs->paramDefaults[$name] ?? [] as $d) {
                if ($d === null) { $req = $req + 1; }
            }
        } elseif (isset($this->allTwinTot[$name])) {
            $tot = $this->allTwinTot[$name];
            if ($argc <= $tot) { return ''; }
            $req = $this->builtinTwinReq[$name] ?? $tot;
        } else {
            return '';
        }
        $msg = $this->dynfPublicName($name) . '() expects ' . ($req === $tot ? 'exactly' : 'at most') . ' '
            . (string)$tot . ($tot === 1 ? ' argument, ' : ' arguments, ') . (string)$argc . ' given';
        if (\getenv('MANTICORE_SURPLUS_TRACE') !== false) {
            \Manticore\dprint('surplus: ' . ($this->frame !== null ? $this->frame->name : '?') . ': ' . $msg);
        }
        $out = '';
        foreach ($c->args as $a) {
            if ($this->invokeArgRunsCode($a)) { $out .= $this->emitNode($a); }
        }
        return $out . $this->emitNode(new Call('__mir_throw_argcount_error', [
            new \Compile\Mir\StringConst($msg, Type::string_()),
        ], Type::cell()));
    }

    private function emitCallUnguarded(Call $n): string
    {
        $c = $n;
        $b = $this->emitBuiltin($c);
        // Set AFTER the emitter returns, so a nested argument call cannot leave
        // the flag describing the wrong node: the OUTERMOST call finishes last.
        // {@see emitDiscardedCallRelease} — the ownership convention differs
        // between a builtin and a user body, and with a bootstrap shim (a
        // same-named PHP body under a builtin, as `strpos`/`array_keys` already
        // ship) the name alone can no longer tell them apart.
        if ($b !== null) { $this->lastCallWasBuiltin = true; return $b; }
        $this->lastCallWasBuiltin = false;
        // Nothing will define this symbol, so php's runtime
        // `Error: Call to undefined function f()` is the answer — raised when
        // the call is reached, which for symfony/cache's `apcu_add` behind an
        // `extension_loaded('apcu')` guard is never. Emitting the call anyway
        // put an undefined symbol in the module and clang killed the build,
        // strictly stricter than php.
        //
        // Asked HERE, and asked of {@see definedFns}, because that is the
        // linker's own question answered by the linker's own table: every
        // function the module defines PLUS every declare-only extern a linked
        // library's `.sig` brought in, filled by the pre-pass above before any
        // body is emitted. Everything the emitter inlines has already returned
        // from emitBuiltin one line up, so the runtime plumbing never reaches
        // this test.
        //
        // The first attempt asked `functionIsKnown` at LOWERING instead, and it
        // was wrong four different ways: that predicate answers what
        // `function_exists` must report, which by design differs from what
        // links (HIDDEN_FNS links while reporting absent; `__mir_*`/`__mc_*` are
        // hidden but called from the prelude; `fn_to_ptr` is an emitter builtin
        // in none of the name tables; and a stdlib name lowered inside GENERATED
        // prelude source has no fnDecl yet). It also poisoned lib/*.o with throw
        // stubs that outlived the source fix by a generation.
        if (!isset($this->definedFns[$this->mangle($c->function)])) {
            $this->undefinedCalls[\ltrim($c->function, '\\')] = true;
            $thr = new Call(
                '__mir_throw_error',
                [new \Compile\Mir\StringConst(
                    'Call to undefined function ' . \ltrim($c->function, '\\') . '()',
                    Type::string_())],
                Type::cell(),
            );
            return $this->emitBuiltin($thr) ?? '';
        }
        $out = $this->deprecatedFnDiag($c);
        $argList = '';
        $first = true;
        $mask = $this->sigs->refParams[$c->function] ?? [];
        $tmask = $this->sigs->taggedParams[$c->function] ?? [];
        $camask = $this->sigs->cellArgParams[$c->function] ?? [];
        $ahmask = $this->sigs->arrayHintedParams[$c->function] ?? [];
        $ptypes = $this->sigs->paramTypes[$c->function] ?? [];
        $ai = 0;
        $omitRefDrops = '';
        $this->argsRenderScalars = !isset($this->ffiFns[$c->function]) && $ptypes !== [];
        // Fresh string-temp arg carriers freed after the call: a borrow the
        // callee retains if it keeps it (the +1 convention), so the caller's
        // transient is dead once the call returns.
        $argTemps = [];
        /** @var array<int,array{0:\Compile\Mir\Node,1:string}> boxed cell args to drop after the call */
        $cellBoxDrops = [];
        // Cell lvalues unboxed into a scratch slot for a raw-payload by-ref
        // param, re-boxed into the caller's slot after the call. Parallel.
        $reboxSlots = [];
        $reboxTmps = [];
        // The mirror direction: raw caller lvalue → cell by-ref param. Parallel
        // with the caller's own types, which the write-back unboxes to.
        $cellBoxSlots = [];
        $cellBoxTmps = [];
        $cellBoxTypes = [];
        // A CONCRETE-element array lvalue handed to a by-ref param whose own
        // element channel is erased or cell: the callee may hand back a buffer
        // it cellified (the sort family rebuilds `array &$arr` as cells), so
        // the caller's static claim is re-established after the call
        // (`__mir_array_conform`). Parallel slot-address / kind-code arrays.
        $conformSlots = [];
        $conformKinds = [];
        // Fresh owned obj/vec/assoc temps passed to a borrow param: same
        // borrow-everything contract as the string temps (a keeping callee
        // retains; see the retain categories) — the caller's transient is
        // dead once the call returns. Parallel reg/flavor arrays.
        $rcArgRegs = [];
        $rcArgFlavs = [];
        // A func-args callee's surplus arguments ride the overflow channel, so
        // they must not also ride the call — the callee has no parameter for
        // them and the emitted call would not match its `declare`.
        $spreadPack = '';
        $callArgs = $this->faCallArgs($c->function, $c->args);
        $out .= $this->trampBindPrepare($callArgs, $mask, 0, $ptypes, true, $c->function);
        foreach ($callArgs as $a) {
            // Argument unpacking `f(...$arr)`: expand the array into the callee's
            // remaining positional params (arr[0], arr[1], …). Fixed-arity; the
            // element values pass raw (matches int/string/cell params).
            if ($a->kind === Node::KIND_SPREAD) {
                $operand = $a->operand;
                $out .= $this->emitSpreadOperand($operand);
                $arr = $this->lastValue;
                $spreadPack = $arr;
                $elemType = $operand->type->element ?? null;
                $this->spreadFillReleases = true;
                [$sir, $sregs] = $this->emitSpreadFill($arr, $ai, $ptypes, $tmask,
                                                       $elemType, $c->function, $operand->type);
                $this->spreadFillReleases = false;
                $out .= $sir;
                // A variadic tail it rebuilt is released after the call like any call temp.
                foreach ($this->spreadFillOwned as $sown) { $rcArgRegs[] = $sown[0]; $rcArgFlavs[] = $sown[1]; }
                $this->spreadFillOwned = [];
                foreach ($sregs as $rg) {
                    if (!$first) { $argList .= ', '; }
                    $first = false;
                    $argList .= 'i64 ' . $rg;
                }
                $ai = \count($ptypes);
                continue;
            }
            if (!$first) { $argList .= ', '; }
            $first = false;
            if (($mask[$ai] ?? false) && $this->isByRefAddressable($a)
                && $this->byRefNeedsCellUnbox($a, $ptypes, $ai)
            ) {
                // Cell lvalue → raw-payload by-ref param: hand the callee a
                // scratch slot holding the decoded payload, then re-box what it
                // left back into the caller's slot. Passing the cell slot
                // directly makes the callee deref the tag bits.
                $out .= $this->emitByRefCellUnboxArg($a, $ptypes[$ai] ?? null, $this->byRefArgErrCtx($c->function, $ai));
                $argList .= 'i64 ' . $this->lastValue;
                $reboxSlots[] = $this->refBoxSlot;
                $reboxTmps[] = $this->refBoxTmp;
            } elseif (($mask[$ai] ?? false) && $this->isByRefAddressable($a)
                && $this->byRefNeedsCellBox($a, $ptypes, $ai)
            ) {
                $out .= $this->emitByRefCellBox($a);
                $argList .= 'i64 ' . $this->lastValue;
                $cellBoxSlots[] = $this->refBoxSlot;
                $cellBoxTmps[] = $this->refBoxTmp;
                $cellBoxTypes[] = $a->type;
            } elseif (($mask[$ai] ?? false) && $this->isByRefAddressable($a)) {
                // By-ref param fed an addressable lvalue (plain local or
                // `$obj->prop`): pass the address so the callee's writes land
                // in the caller's slot / the object's field.
                $out .= $this->byRefAddrOf($a);
                $argList .= 'i64 ' . $this->lastValue;
                $ck = $this->byRefConformKind($a, $ptypes, $ai);
                if ($ck !== null) {
                    $conformSlots[] = $this->lastValue;
                    $conformKinds[] = $ck;
                }
            } elseif (($mask[$ai] ?? false) && $a->kind !== Node::KIND_LOAD_LOCAL) {
                // By-ref param with a non-lvalue arg — an OMITTED default
                // (`&$r = null` called without the arg) reaches here as the
                // filled default expr. Back it with a throwaway stack slot so
                // the callee's write lands somewhere (PHP discards it) instead
                // of dereferencing a null address.
                $out .= $this->emitRefValueSlot($a, $ptypes[$ai] ?? null, $c->srcArgc, $ai - $c->recvArgs, $ahmask[$ai] ?? false,
                    $c->function, $ai);
                $argList .= 'i64 ' . $this->lastValue;
                $omitRefDrops .= $this->lastRefSlotDrop;
            } elseif (($camask[$ai] ?? false)
                && $a->type->isArray() && $a->type->element !== null
                && $a->type->element->kind !== Type::KIND_CELL
                && $a->type->element->kind !== Type::KIND_UNKNOWN) {
                // A `#[CellArg]` param (element-CONSUMING, e.g. fputcsv's $fields)
                // fed a concrete-element array: rebuild it with each element boxed
                // so the once-compiled stdlib callee — which reads element VALUES
                // as tagged cells — sees a self-describing array instead of raw
                // slots it would decode as garbage. Gated by the sig flag so
                // element-PRESERVING passthrough fns (array_merge/combine) keep
                // the raw repr. cell/unknown elements are already tag-safe.
                $out .= $this->emitNode($a);
                $out .= $this->emitCellifyArrayRaw($a->type->element);
                $out .= $this->coerceToI64();
                $argList .= 'i64 ' . $this->lastValue;
            } elseif ((($tmask[$ai] ?? false) || $this->isNameIntoCallable($ptypes[$ai] ?? null, $a))
                && $a->type->kind !== Type::KIND_CELL) {
                // Tagged (mixed/union) param: NaN-box the arg by its
                // static type so the callee can read its runtime tag.
                // A function-NAME string bound to a `callable` param rides the
                // same way: a raw string word carries no tag a `callable` slot
                // could tell from a closure env.
                $out .= $this->emitArgCollectingLitElems($a, null, false);
                $this->cellifyMoveBlocked = true;
                $out .= $this->boxToCell($a->type, $a);
                $this->cellifyMoveBlocked = false;
                $argList .= 'i64 ' . $this->lastValue;
                // ★ What the box left behind is the CALLER's. A concrete-element
                // vec/assoc is REBUILT into a fresh cell array here, and a
                // STRING box re-tags the same pointer — neither has any other
                // owner, and this arm registered no post-call release at all, so
                // both rode out of every `f(mixed $v)` call. That is the whole
                // of `json_encode($rows, JSON_PRETTY_PRINT)`: one rebuilt
                // 2000-row array per call, 500 KB a call. The predicate is the
                // one the cell-taking BUILTINS already use, so the two paths
                // cannot drift.
                $cellBoxDrops[] = [$a, $this->lastValue];
            } else {
                $litMark = \count($this->litElemDropRegs);
                $out .= $this->emitArgCollectingLitElems($a, ($camask[$ai] ?? false) ? null : ($ptypes[$ai] ?? null));
                // ABI: every fn takes i64 args. Float / ptr values
                // cross the boundary as the bit-pattern in i64.
                $out .= $this->coerceToI64();
                // A fresh CELL temp must be dropped by its TAGGED word:
                // unboxCellArg strips the tag for the callee's raw param, and
                // __mir_cell_drop cannot dispatch on a bare payload — it read
                // the untagged pointer as "not a cell" and freed nothing, so
                // `trim(json_encode($x))` leaked the whole document.
                $cellArgTemp = $this->isFreshCellTemp($a) ? $this->lastValue : '';
                $this->objArgHead = $c->objArgHeads[$ai] ?? '';
                $out .= $this->unboxCellArg($a, $ptypes, $ai, $ahmask);
                $this->objArgHead = '';
                $cso = $this->takeCellStrArgOwn();
                if ($cso !== '') { $argTemps[] = $cso; }
                $argList .= 'i64 ' . $this->lastValue;
                if ($cellArgTemp !== '') {
                    $rcArgRegs[] = $cellArgTemp; $rcArgFlavs[] = 'cell';
                } elseif ($this->takeScalarStrArgTemp() || $this->isFreshStringTemp($a)) {
                    $argTemps[] = $this->lastValue;
                } else {
                    $rf = $this->freshRcArgFlavor($a);
                    if ($rf !== '') { $rcArgRegs[] = $this->lastValue; $rcArgFlavs[] = $rf; }
                }
                $this->takeLitElemDrops($litMark, true, $rcArgRegs, $rcArgFlavs, $this->lastValue);
            }
            $ai = $ai + 1;
        }
        $this->argsRenderScalars = false;
        // Trailing params the call omitted. Lowering normally fills these from
        // the callee's declaration ({@see LowerFns::defaultFillArgs}), but only
        // when that declaration is known where the call is lowered — a call in a
        // GENERATED prelude can be lowered before the stdlib's `.sig` decls are
        // in scope, and then the call carries fewer arguments than the callee
        // has parameters. Harmless for a by-value param; for a BY-REF one the
        // callee writes through an ABI slot the caller never set, which is how
        // `str_replace('::', ':', $en)` in the enum serializer corrupted the
        // string it had just built (the `";` terminator became `\x01`) and made
        // unserialize SIGSEGV. The emitter always knows the signature, so it is
        // the right place to close the gap; the object paths already padded here
        // and inherited the same by-ref hazard.
        $out .= $this->emitDefaultArgPad($c->function, $ai, !$first);
        $argList .= $this->lastPadArgs;
        $omitRefDrops .= $this->lastPadDrops;
        // …and the mirror question: arguments the callee has NO parameter for
        // are truncated off the call ({@see EmitLlvm::faCallArgs}) but php still
        // evaluates them, so they are emitted here for their effects.
        $out .= $this->surplusArgEffects($c->function, $c->args);
        $reg = $this->ssa->allocReg();
        $mangled = $this->mangle($c->function);
        // A `manticore_rt_*` callee with no PHP definition is a native
        // FFI-boundary primitive — declare it as an extern so the module
        // assembles (link-stubbed by tools/link_stubs.sh).
        if (!isset($this->definedFns[$mangled])
            && \substr($mangled, 0, 13) === 'manticore_rt_'
            && !isset($this->rtExterns[$mangled])
        ) {
            $ptypes = '';
            $pi = 0;
            foreach ($c->args as $ignored) {
                if ($pi > 0) { $ptypes .= ', '; }
                $ptypes .= 'i64';
                $pi = $pi + 1;
            }
            $this->rtExterns[$mangled] =
                'declare i64 @manticore_' . $mangled . '(' . $ptypes . ')';
        }
        // Backtrace frame around a user call (not an rt_ FFI primitive).
        $btName = '';
        if ($this->rt->needsBacktrace && \substr($mangled, 0, 13) !== 'manticore_rt_') {
            $btName = $c->function;
            $bs = \strrpos($btName, '\\');
            if ($bs !== false) { $btName = \substr($btName, $bs + 1); }
            $out .= $this->btPush($btName, $n->line);
        }
        $out .= $this->faPush($c->function, $c->srcArgc, $c->args, 0, $spreadPack);
        // The call's own temps are listed for an unwind, which skips the releases below.
        $tmpHeld = 0;
        // ponytail: `$r = &f(temp)` still leaks the temp, the reference may point into it
        $dropsTemps = !($this->sigs->returnsByRef[$c->function] ?? false) || !$this->rawRefCall;
        if ($dropsTemps) {
            foreach ($rcArgRegs as $ti => $rg) {
                $hold = $this->ehTmpPush($rg, $rcArgFlavs[$ti]);
                if ($hold !== '') { $out .= $hold; $tmpHeld = $tmpHeld + 1; }
            }
        }
        $out .= '  ' . $reg . ' = call i64 @manticore_' . $this->ffiCallee($c->function, $callArgs)
              . '(' . $argList . ")" . ($tmpHeld > 0 ? ' ;!t' : '') . "\n";
        if ($btName !== '') { $out .= $this->btPop(); }
        $out .= $omitRefDrops;
        // Re-box each unboxed by-ref arg. The value is READ BACK, not assumed
        // unchanged: sort()/usort() reorder in place but may hand back a
        // different buffer. Boxed as vec[cell] so boxToCell takes the flat
        // box_array path — a concrete element type would make it REBUILD the
        // array, which would silently break the by-ref aliasing the caller
        // expects.
        $bi = 0;
        $ci2 = 0;
        foreach ($conformSlots as $cslot) {
            $csp = $this->ssa->allocReg();
            $out .= '  ' . $csp . ' = inttoptr i64 ' . $cslot . " to ptr\n";
            $cap = $this->ssa->allocReg();
            $out .= '  ' . $cap . ' = load ptr, ptr ' . $csp . "\n";
            $out .= '  call void @__mir_array_conform(ptr ' . $cap . ', i64 ' . (string)$conformKinds[$ci2] . ")\n";
            $ci2 = $ci2 + 1;
        }
        $out .= $this->emitByRefCellRebox($reboxSlots, $reboxTmps);
        $ci = 0;
        foreach ($cellBoxTmps as $ctmp) {
            $out .= $this->emitByRefCellWriteBack($ctmp, $cellBoxSlots[$ci], $cellBoxTypes[$ci]);
            $ci = $ci + 1;
        }
        // By-ref-returning callee yields an address. In value context
        // (everything but a `$r = &fn()` bind) deref it to the value, which takes
        // its own count here: the address may point into an argument freed below.
        if (($this->sigs->returnsByRef[$c->function] ?? false) && !$this->rawRefCall) {
            $out .= $this->byRefReturnReadIr($reg, $this->sigs->returnType[$c->function] ?? $n->type);
            $reg = $this->lastValue;
        }
        // Free fresh string-temp args now the callee has read (and retained
        // if kept) them. Skipped when the caller binds the returned address.
        if ($dropsTemps) {
            $out .= $this->freeStrArgTemps($argTemps);
            foreach ($cellBoxDrops as $cbd) {
                $out .= $this->cellBoxTempDrop($cbd[0]->type, $cbd[1], $cbd[0]);
            }
            $ri = 0;
            foreach ($rcArgRegs as $rg) {
                $out .= $this->rcReleaseReg($rg, $rcArgFlavs[$ri]);
                $ri = $ri + 1;
            }
            $out .= $this->ehTmpPop($tmpHeld);
        }
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        // If the inferred return type is float, bitcast the i64
        // back to a usable double for the caller side.
        if ($n->type->kind === Type::KIND_FLOAT) {
            $regF = $this->ssa->allocReg();
            $out .= '  ' . $regF . ' = bitcast i64 ' . $reg . " to double\n";
            $this->lastValue = $regF;
            $this->lastValueType = 'double';
        }
        if ($n->type->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }
}
