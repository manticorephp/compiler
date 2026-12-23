<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\Block;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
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
 * Arrays: literals, element reads and writes, and the vec / assoc paths of the
 * unified PhpArray runtime.
 *
 * A trait on the one {@see EmitLlvm} host — the split is by concern, so a reader
 * opens the file for the thing they are looking at instead of scrolling one
 * 8k-line class. State stays on the host and its collaborators.
 */
trait EmitLlvmArrays
{
    /**
     * Number of array-nesting levels to deep-copy for a sound by-value copy of
     * an array of type `$t`, or -1 when a copy is unsound (a cell/obj/unknown
     * element, whose sharing/rc a flat memcpy can't model). 0 = a leaf element
     * (scalar / string — a flat `__mir_array_copy` fully separates it). N = the
     * element is itself an N-deep VEC of copyable arrays (`vec[vec[int]]` → 1),
     * so each level must be cloned. Restricted to VEC element arrays — an assoc
     * (hashed) element can't be index-walked by the deep copier. */
    private function arrayCopyDepth(Type $t): int
    {
        $e = $t->element;
        if ($e === null) { return -1; }
        $k = $e->kind;
        if ($k === Type::KIND_INT || $k === Type::KIND_FLOAT
            || $k === Type::KIND_STRING || $k === Type::KIND_BOOL) {
            return 0;   // flat copy sound for a vec OR an assoc of scalars
        }
        // A nested VEC element needs each level cloned — but the deep copier
        // index-walks the OUTER, so the outer must be a vec (a hashed assoc can't
        // be index-walked). An assoc-of-arrays is left borrowed.
        if ($k === Type::KIND_ARRAY && $e->isVec() && $t->isVec()) {
            $inner = $this->arrayCopyDepth($e);
            return $inner < 0 ? -1 : $inner + 1;
        }
        return -1;
    }

    /**
     * `$a[$k]` is by-ref addressable when it names an INT-keyed element of an
     * array container (a local, a global, or an object property). The runtime
     * ref-slot helper is int-only; string / cell keys and string-char indexing
     * (`$s[0]`) fall back to a value copy.
     */
    private function arrayElemAddressable(ArrayAccess_ $aa, bool $append = false): bool
    {
        if (!$append && !$this->arrayElemKeyKind($aa->index)) { return false; }
        if (!$this->containerAddressable($aa->array)) { return false; }
        // A nested container is opened into a raw scratch word whatever its
        // static type ({@see containerCellPtr}).
        if ($aa->array->kind === Node::KIND_ARRAY_ACCESS) { return true; }
        // Base must be a genuine (raw-pointer) array container. A bare-array
        // property read can infer UNKNOWN, so consult the declared prop type.
        if ($aa->array->type->isArray()) { return true; }
        // An ERASED array (a bare `array` hint, a json_decode result) is a RAW
        // pointer whose elements are cells; the cell lvalue then rides the
        // unbox / re-box path of the by-ref call. Without this the element was
        // copied into a throwaway slot holding a boxed cell the callee read raw.
        if ($aa->array->kind === Node::KIND_LOAD_LOCAL
            && ($aa->array->type->kind === Type::KIND_UNKNOWN || $aa->array->type->kind === Type::KIND_CELL)) { return true; }
        if ($aa->array->kind === Node::KIND_PROPERTY_ACCESS) {
            $pa = $aa->array;
            $cls = $pa->object->type->class ?? '';
            if ($cls !== '' && isset($this->classes[$cls])) {
                $pt = $this->classes[$cls]->propertyTypes[$pa->property] ?? null;
                if ($pt !== null && $pt->isArray()) { return true; }
            }
        }
        return false;
    }

    /** The runtime ref-slot helpers key on int or string; `true` when `$index`
     *  is one of those (a `null` append, cell, or float key is not addressable).
     *  Returns 'int' or 'str' for {@see byRefAddrOf}, or null when unsupported. */
    private function arrayElemKeyKind(Node $index): ?string
    {
        $k = $index->type->kind;
        if ($k === Type::KIND_INT || $index->kind === Node::KIND_INT_CONST) {
            return 'int';
        }
        if ($k === Type::KIND_STRING || $index->kind === Node::KIND_STRING_CONST) {
            return 'str';
        }
        if ($k === Type::KIND_CELL) { return 'cell'; }
        return null;
    }

    /** A bool/float/null offset is neither the int nor the string channel: an ERASED subject
     *  that turns out to be an ArrayAccess object must receive it boxed, as written. */
    private function keyNeedsBoxing(Node $index): bool
    {
        $k = $index->type->kind;
        return $k === Type::KIND_BOOL || $k === Type::KIND_FLOAT || $k === Type::KIND_NULL;
    }

    /**
     * Does this subscript key have to ride the CELL key channel — the one that
     * dispatches int-vs-string on the NaN tag at runtime?
     *
     * A cell key obviously does. So does an ERASED one: a key read out of an
     * erased container comes back NaN-boxed, and the int channel then hashed the
     * tag bits. symfony's `$commands[$name]`, where `$name` is an element of an
     * erased `$namespace['commands']`, missed every entry — `isset` answered
     * false and the lookup returned null, which the next `->getName()` faulted on.
     * The cell helpers treat an untagged word as an int key ({@see
     * EmitLlvmExpr::cellKeyRuntime} → `__mir_ckey_unbox_int`), so this is the
     * identity on a key that really was a raw int.
     */
    private function keyRidesCellChannel(Node $index): bool
    {
        $k = $index->type->kind;
        return $k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN;
    }

    private function emitArrayLit(ArrayLit $n): string
    {
        $this->arena->vecAllocated = false;
        return $this->emitArrayLitUnified($n);
    }

    /**
     * Lower the just-emitted subject of a subscript / isset / unset to the array
     * POINTER it stands for.
     *
     * A CELL base obviously carries the pointer NaN-boxed. So does an UNKNOWN
     * one: an `IteratorAggregate` whose `getIterator()` is declared
     * `\Traversable` gives the foreach value var no type at all, and the word it
     * holds is the generator's shallow-boxed `current` — a TAGGED array. The raw
     * inttoptr then read the tag bits as an address, so `isset($row[$column])`
     * answered false for every cell and symfony's Table computed every column
     * width as 0 (` -- -- -- ` instead of ` -------- ----- ---------- `).
     * The 48-bit payload mask is the identity on an already-raw pointer, so this
     * is free for every other erased carrier.
     */
    private function arrayBaseToPtr(Type $baseType): string
    {
        $k = $baseType->kind;
        if ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN) { return $this->cellToPtr(); }
        return $this->coerceToPtr();
    }

    /** PHP canonicalises a numeric-string offset only for ARRAYS: a statically-known ArrayAccess
     *  object gets the literal as written. An ERASED base keeps the folded key for its array arm;
     *  its object arms rebuild the string themselves ({@see \Compile\Mir\IntConst::asWritten}). */
    private function keyAsWritten(Node $base, Node $idx): Node
    {
        if ($base->type->kind !== Type::KIND_OBJ
            || !$this->isArrayAccessClass($base->type->class ?? '')) { return $idx; }
        return \Compile\Mir\IntConst::asWritten($idx);
    }

    /** Whether `$cls` or any class below it implements ArrayAccess; an unknown class is assumed to (true). */
    /** Whether an object typed `$cls` is read through `offsetGet`: it implements ArrayAccess, or an interface /
     *  base class does not declare it but a class below it does (`$this->app['x']` over a contract). */
    private function isArrayAccessClass(string $cls): bool
    {
        return $cls !== '' && ($this->classImplements($cls, 'ArrayAccess') || $this->mayBeArrayAccess($cls));
    }

    private function mayBeArrayAccess(string $cls): bool
    {
        if ($cls === '' || !isset($this->classes[$cls])) { return true; }
        foreach ($this->classes as $name => $_cd) {
            if ($this->classImplements($name, 'ArrayAccess') && $this->classIsA($name, $cls)) { return true; }
        }
        return false;
    }
    private function emitArrayAccess(ArrayAccess_ $n): string
    {
        $aa = $n;
        // `$s[$i]` on a string → fresh 1-char string. Negative index counts
        // from the end; out-of-range yields "" (both handled by the helper).
        if ($aa->array->type->kind === Type::KIND_STRING) {
            // A PROBE (`empty($s[$k])`, `$s[$k] ?? d`) asks whether the offset
            // exists, as isset does: a key php cannot use is absent, not an error.
            // A probe that is the BASE of another string fetch (`$s['1x'][0]`)
            // is php's IS-mode fetch instead ({@see emitStrOffsetBase}).
            $mode = $this->strOffsetSpine ? 'coalesce' : ($aa->probe ? 'isset' : 'read');
            $this->strOffsetSpine = false;
            $out = $this->emitStrOffsetBase($aa->array);
            $out .= $this->coerceToPtr();
            $base = $this->lastValue;
            $out .= $this->emitNode($aa->index);
            $out .= $this->coerceStrOffset($aa->index, $mode);
            $idx = $this->lastValue;
            if ($mode === 'read' && $aa->missThrows) {
                $out .= $this->strOffsetRangeCheck($base, $idx);
            }
            $buf = $this->ssa->allocReg();
            $out .= '  ' . $buf . ' = call ptr @__mir_str_char_at(ptr '
                  . $base . ', i64 ' . $idx . ")\n";
            // `mkstr($i)[0]` — the BASE string was a fresh temp and char_at mints
            // a NEW one-char buffer, so the result cannot alias it: free the
            // base. (The generic {@see EmitLlvm::baseTempRelease} refuses this
            // one — its result is a string, which for every OTHER read shape is
            // borrowed from the base.)
            $out .= $this->freeStrTemp($aa->array, $base);
            $this->lastValue = $buf;
            $this->lastValueType = 'ptr';
            return $out;
        }
        // `$obj[$k]` on an ArrayAccess object → `$obj->offsetGet($k)`.
        if ($aa->array->type->kind === Type::KIND_OBJ
            && $this->isArrayAccessClass($aa->array->type->class ?? '')) {
            // A bound SplFixedArray<Class> read is typed the class
            // ({@see InferNodes::inferArrayAccess}); the call and the inline
            // load both answer the CELL word, which is unboxed to the pointer.
            // A probe or write-base fetch (`$ao['q']['n'] ?? d`, `unset($ao['q']['n'])`) on ArrayObject / ArrayIterator is php's
            // quiet IS-mode fetch: their `__mcGetW` answers null for a missing element (#718).
            $acls = \ltrim($aa->array->type->class ?? '', '\\');
            if (($aa->probe || !$aa->missThrows) && ($acls === 'ArrayObject' || $acls === 'ArrayIterator')) {
                return $this->emitMethodCall(new \Compile\Mir\MethodCall_($aa->array, '__mcGetW',
                    [$this->keyAsWritten($aa->array, $aa->index)], $n->type));
            }
            $wantObj = $n->type->kind === Type::KIND_OBJ && $this->fixedArrayIsPlain($aa);
            $mc = new \Compile\Mir\MethodCall_($aa->array, 'offsetGet', [$this->keyAsWritten($aa->array, $aa->index)], $wantObj ? Type::cell() : $n->type);
            $fast = $this->emitFixedArrayGet($aa, $mc);
            if ($fast !== null) { return $wantObj ? $fast . $this->unboxFixedElemObj() : $fast; }
            $fast = $this->emitNbufGet($aa, $mc);
            if ($fast !== null) { return $fast; }
            $fast = $this->emitHmapCall($mc, true);
            if ($fast !== null) { return $fast; }
            if ($this->fixedArrayIsPlain($aa)) {
                $borrow = $this->emitFixedArrayCallBorrow($mc);
                return $wantObj ? $borrow . $this->unboxFixedElemObj() : $borrow;
            }
            return $this->emitMethodCall($mc);
        }
        // `$obj[$k]` on an object NO subtype of which implements ArrayAccess: php
        // throws; the array path below would read the object's header as a table.
        if ($aa->array->type->kind === Type::KIND_OBJ && !$this->mayBeArrayAccess($aa->array->type->class ?? '')) {
            $out = $this->emitNode($aa->array) . $this->emitNode($aa->index);
            $out .= $this->emitThrowError('Cannot use object of type ' . \ltrim($aa->array->type->class, '\\') . ' as array');
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return $out;
        }
        // `$erased[$k]` — a cell/unknown subject is an OBJECT, a STRING or an
        // ARRAY only at run time, so the static type cannot pick a path. One
        // dispatch on the NaN-box nibble decides all three ({@see
        // emitErasedIndexGet}).
        //
        // ⚠ This used to be TWO guards, and the first SHADOWED the second: the
        // ArrayAccess arm fired whenever ANY class in the module implements
        // ArrayAccess — true of every real application — which made the string
        // arm below it unreachable, and the string arm additionally demanded a
        // statically INT index, so it was skipped even where it did run.
        // symfony's generate_operator_regex.php is the witness on both counts:
        // `foreach ($ops as $op => $len)` over a vec[cell] types BOTH as cells,
        // and `$op[$len - 1]` handed a string pointer to __mir_array_get_int.
        // `$op[0]` worked, which is what made this look like a base-type bug.
        if ($aa->array->type->kind === Type::KIND_CELL
            || $aa->array->type->kind === Type::KIND_UNKNOWN) {
            return $this->emitErasedIndexGet($n, $aa);
        }
        return $this->emitArrayAccessUnified($n, $aa);
    }

    /**
     * `$fixed[$i]` on a SplFixedArray whose `offsetGet` is the prelude's own,
     * with an INT index: load the buffer's cell word in place when in range,
     * else call `offsetGet` (which throws php's error). php-cs-fixer's `Tokens`
     * is a SplFixedArray and `$tokens[$i]` is its hottest expression; in Zend
     * it is C.
     *
     * The result is a BORROW, as every element read is: the node is an
     * ArrayAccess_, and every consumer — the ownership plan, argument and
     * receiver temps, returns — reads it as one. The buffer keeps the word alive,
     * so the call arm gives its +1 straight back. Handing out the call's +1
     * instead leaked every token each `$tokens[$i]->…` touched.
     * null when the shape does not apply.
     */
    private function emitFixedArrayGet(ArrayAccess_ $aa, \Compile\Mir\MethodCall_ $mc): ?string
    {
        if (!$this->fixedArrayIsPlain($aa)) { return null; }
        $cls = \ltrim((string)($aa->array->type->class ?? ''), '\\');
        $ik = $aa->index->type->kind;
        if ($ik !== Type::KIND_INT && $ik !== Type::KIND_CELL) { return null; }
        $cd = $this->classes[$cls] ?? null;
        if ($cd === null) { return null; }
        $bufOff = $cd->propertyOffset('__mcbuf');
        if ($bufOff < 0) { return null; }
        // The receiver is read twice (the test, the slow call): a plain local only.
        if (!\Compile\Mir\NbufInline::pureReceiver($aa->array) || !$this->pureIntExpr($aa->index)) { return null; }
        $out = $this->emitNode($aa->array);
        $out .= $this->coerceToPtr();
        $obj = $this->lastValue;
        $out .= $this->emitNode($aa->index);
        $out .= $this->coerceToI64();
        $idx = $this->lastValue;
        // A cell index (`?int` from getNextMeaningfulToken) takes the fast arm
        // only when it IS an int: anything else fails the range test below by
        // being mapped to -1, and the offsetGet call applies php's rule.
        if ($ik === Type::KIND_CELL) {
            $hi = $this->ssa->allocReg();
            $out .= '  ' . $hi . ' = lshr i64 ' . $idx . ", 48\n";
            $isInt = $this->ssa->allocReg();
            $out .= '  ' . $isInt . ' = icmp eq i64 ' . $hi . ", 65521\n";
            $sh = $this->ssa->allocReg();
            $out .= '  ' . $sh . ' = shl i64 ' . $idx . ", 16\n";
            $iv = $this->ssa->allocReg();
            $out .= '  ' . $iv . ' = ashr i64 ' . $sh . ", 16\n";
            $sel = $this->ssa->allocReg();
            $out .= '  ' . $sel . ' = select i1 ' . $isInt . ', i64 ' . $iv . ", i64 -1\n";
            $idx = $sel;
        }
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $data = '';
        $inb = '';
        $out .= $this->nbufProbe($obj, $bufOff, $idx, $data, $inb);
        $fastL = $this->ssa->allocLabel('sfa.fast');
        $slowL = $this->ssa->allocLabel('sfa.slow');
        $endL = $this->ssa->allocLabel('sfa.end');
        $out .= '  br i1 ' . $inb . ', label %' . $fastL . ', label %' . $slowL . "\n";
        $out .= $fastL . ":\n";
        $ep = $this->ssa->allocReg();
        $out .= '  ' . $ep . ' = getelementptr inbounds i64, ptr ' . $data . ', i64 ' . $idx . "\n";
        $cv = $this->ssa->allocReg();
        $out .= '  ' . $cv . ' = load i64, ptr ' . $ep . "\n";
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out .= '  store i64 ' . $cv . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $slowL . ":\n";
        $out .= $this->emitFixedArrayCallBorrow($mc);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        $this->markCellOpaque($r);
        return $out;
    }

    /**
     * The cell word in lastValue as the object POINTER it carries: the payload
     * when the tag is OBJECT, else null. The element of a SplFixedArray bound to
     * a class is that class's cell, boxed by `offsetSet`.
     */
    private function unboxFixedElemObj(): string
    {
        $w = $this->lastValue;
        $m = $this->ssa->allocReg();
        $out = '  ' . $m . ' = and i64 ' . $w . ", 281474976710655\n";
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = lshr i64 ' . $w . ", " . (string)\Compile\MemoryAbi::CELL_TAG_SHIFT . "\n";
        $tag = $this->ssa->allocReg();
        $out .= '  ' . $tag . ' = and i64 ' . $sh . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_MASK . "\n";
        $isObj = $this->ssa->allocReg();
        $out .= '  ' . $isObj . ' = icmp eq i64 ' . $tag . ', ' . (string)\Compile\MemoryAbi::CELL_TAG_OBJ . "\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = select i1 ' . $isObj . ', i64 ' . $m . ", i64 0\n";
        $this->lastValue = $p;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** Whether every class `$aa`'s receiver can be reads through the
     *  prelude SplFixedArray::offsetGet (a subclass override owns its own
     *  semantics, and its own return convention). */
    private function fixedArrayIsPlain(ArrayAccess_ $aa): bool
    {
        $cls = \ltrim((string)($aa->array->type->class ?? ''), '\\');
        if ($cls === '' || !$this->classIsA($cls, 'SplFixedArray')) { return false; }
        if (!isset($this->fixedArrayPlain[$cls])) {
            $plain = true;
            foreach ($this->classes as $sub) {
                if ($this->classIsA($sub->name, $cls)
                    && $this->resolveMethodClass($sub->name, 'offsetGet') !== 'SplFixedArray') { $plain = false; break; }
            }
            $this->fixedArrayPlain[$cls] = $plain;
        }
        return $this->fixedArrayPlain[$cls];
    }

    /** `offsetGet` on a plain SplFixedArray as the BORROW an element read is:
     *  its +1 dropped at once — `__data` still holds the word
     *  ({@see emitFixedArrayGet}). */
    private function emitFixedArrayCallBorrow(\Compile\Mir\MethodCall_ $mc): string
    {
        $out = $this->emitMethodCall($mc);
        $out .= $this->coerceToI64();
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out .= '  call void @__mir_cell_drop(i64 ' . $this->lastValue . ")\n";
        return $out;
    }

    /**
     * A call of the prelude's own `SplFixedArray::offsetSet`, already lowered
     * to `$callIr` over `$argList` (`this`, the index cell, the value cell),
     * with an in-place store in front of it: an INT index inside `__size`, a
     * `__data` buffer this object alone holds (rc 1), packed, of CELL
     * elements, long enough — the store the method body would do, minus the
     * call, the offset rule, the copy-on-write test and the element encoding.
     * Anything else runs the call. php-cs-fixer's Tokens::insertSlices shifts
     * the whole tail through `parent::offsetSet` on every insertion; that call
     * was a fifth of the run. null when the class layout does not apply.
     */
    private function fixedArraySetInline(string $argList, string $callIr, string $callReg, string $resReg): ?string
    {
        $cd = $this->classes['SplFixedArray'] ?? null;
        if ($cd === null) { return null; }
        $bufOff = $cd->propertyOffset('__mcbuf');
        if ($bufOff < 0) { return null; }
        $parts = \explode(', ', $argList);
        if (\count($parts) !== 3) { return null; }
        $regs = [];
        foreach ($parts as $p) {
            if (!\str_starts_with($p, 'i64 ')) { return null; }
            $regs[] = \substr($p, 4);
        }
        $thisW = $regs[0];
        $idxW = $regs[1];
        $valW = $regs[2];
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $intHdr = (string)((1 << 48) | \PHP_INT_MIN | 0x7FF0000000000000);
        $r = fn (): string => $this->ssa->allocReg();
        $obj = $r(); $hi = $r(); $isInt = $r(); $sh = $r(); $iv = $r(); $sel = $r();
        $out = '  ' . $obj . ' = inttoptr i64 ' . $thisW . " to ptr\n";
        $out .= '  ' . $hi . ' = and i64 ' . $idxW . ", -281474976710656\n";
        $out .= '  ' . $isInt . ' = icmp eq i64 ' . $hi . ', ' . $intHdr . "\n";
        $out .= '  ' . $sh . ' = shl i64 ' . $idxW . ", 16\n";
        $out .= '  ' . $iv . ' = ashr i64 ' . $sh . ", 16\n";
        // A non-int index maps to -1, which fails the unsigned range test.
        $out .= '  ' . $sel . ' = select i1 ' . $isInt . ', i64 ' . $iv . ", i64 -1\n";
        $data = '';
        $inb = '';
        $out .= $this->nbufProbe($obj, $bufOff, $sel, $data, $inb);
        $fastL = $this->ssa->allocLabel('sfaset.fast');
        $slowL = $this->ssa->allocLabel('sfaset.slow');
        $endL = $this->ssa->allocLabel('sfaset.end');
        $out .= '  br i1 ' . $inb . ', label %' . $fastL . ', label %' . $slowL . "\n";
        $out .= $fastL . ":\n";
        $slot = $r(); $old = $r();
        $out .= '  ' . $slot . ' = getelementptr inbounds i64, ptr ' . $data . ', i64 ' . $sel . "\n";
        $out .= '  ' . $old . ' = load i64, ptr ' . $slot . "\n";
        $out .= '  call void @__mir_cell_retain(i64 ' . $valW . ")\n";
        $out .= '  store i64 ' . $valW . ', ptr ' . $slot . "\n";
        $out .= '  call void @__mir_cell_drop(i64 ' . $old . ")\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $slowL . ":\n";
        $out .= $callIr;
        // The call may end in another block — an `invoke` inside a `try`
        // continues at its normal destination — so the phi names a block of
        // its own that only the call's fall-through reaches.
        $slowEndL = $this->ssa->allocLabel('sfaset.slowend');
        $out .= '  br label %' . $slowEndL . "\n";
        $out .= $slowEndL . ":\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $out .= '  ' . $resReg . ' = phi i64 [ 0, %' . $fastL . ' ], [ ' . $callReg . ', %' . $slowEndL . " ]\n";
        return $out;
    }

    /** The buffer kind (MemoryAbi::BUF_KIND_*) of a `Manticore\Ds` typed-array
     *  class, 0 for any other class. The classes are final, so the static
     *  class of a receiver IS its run-time class. */
    private function nbufKindOf(string $cls): int
    {
        return \Compile\Mir\NbufInline::kindOf($cls);
    }

    /**
     * Whether property `$pn` of `$cls` is the native-buffer handle of a
     * SplFixedArray (or a subclass): the one slot the OBJECT owns as a buffer —
     * freed by the class drop, deep-copied by `clone`, absent from every
     * property view — so a subclass's own `__destruct` / `__clone` need not
     * know about it. Decided by the class alone (the drop body coalesces by
     * name across modules).
     */
    private function isBufSlot(\Compile\Mir\ClassDef $cls, string $pn): bool
    {
        return $pn === '__mcbuf' && $this->classIsA($cls->name, 'SplFixedArray');
    }

    /** The LLVM element type of a raw buffer kind ('' for BIT, which packs). */
    private function nbufElemTy(int $kind): string
    {
        if ($kind === \Compile\MemoryAbi::BUF_KIND_I8 || $kind === \Compile\MemoryAbi::BUF_KIND_U8) { return 'i8'; }
        if ($kind === \Compile\MemoryAbi::BUF_KIND_I16 || $kind === \Compile\MemoryAbi::BUF_KIND_U16) { return 'i16'; }
        if ($kind === \Compile\MemoryAbi::BUF_KIND_I32 || $kind === \Compile\MemoryAbi::BUF_KIND_U32) { return 'i32'; }
        if ($kind === \Compile\MemoryAbi::BUF_KIND_I64 || $kind === \Compile\MemoryAbi::BUF_KIND_U64) { return 'i64'; }
        if ($kind === \Compile\MemoryAbi::BUF_KIND_F32) { return 'float'; }
        if ($kind === \Compile\MemoryAbi::BUF_KIND_F64) { return 'double'; }
        return '';
    }

    /** An expression the slow arm of an inline element store may evaluate a
     *  second time: no call, no write — locals, properties of a local, static
     *  properties, constants, arithmetic and element reads over those. */
    private function nbufPureExpr(Node $n): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_INT_CONST || $k === Node::KIND_FLOAT_CONST || $k === Node::KIND_BOOL_CONST
            || \Compile\Mir\NbufInline::pureReceiver($n)) { return true; }
        if ($k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL
            || $k === Node::KIND_NEG || $k === Node::KIND_BITOP || $k === Node::KIND_BITNOT
            || $k === Node::KIND_ARRAY_ACCESS) {
            foreach (\Compile\Mir\Walk::children($n) as $c) {
                if (!$this->nbufPureExpr($c)) { return false; }
            }
            return true;
        }
        return false;
    }

    /** Set while {@see nbufEmitReceiver} evaluates a property-held receiver:
     *  the slot load it ends in takes the header tag. */
    private bool $nbufSlotTag = false;

    /**
     * Evaluates the receiver of an inline typed-array access. The load of the
     * slot that holds it — a property of a local, a static property — is
     * tagged as header: an element store cannot overwrite the holder, so a
     * loop loads `$this->buf` once too.
     */
    private function nbufEmitReceiver(Node $arr): string
    {
        $this->nbufSlotTag = $arr->kind !== Node::KIND_LOAD_LOCAL;
        $out = $this->emitNode($arr);
        $this->nbufSlotTag = false;
        return $out;
    }

    /**
     * The `!tbaa` tag of an inline typed-array access: the element bytes
     * (`$elem`) against the handle slot and the length word. An element store
     * can then not clobber the handle or the length, so a loop that only reads
     * and writes elements loads both once. Untagged code (the runtime, any
     * call) still clobbers everything. Nodes: {@see emitPreamble}.
     */
    private function nbufTbaa(bool $elem): string
    {
        $this->rt->needsNbufTbaa = true;
        return $elem ? ', !tbaa !4' : ', !tbaa !3';
    }

    /** Ends the slow arm of an inline raw-kind access: the index or the value
     *  failed the inline test, so `offsetGet` / `offsetSet` threw. Without the
     *  edge back, the loop around the access has no call in it. */
    private function nbufNoReturn(): string
    {
        $this->libcExtra['llvm.trap'] = 'declare void @llvm.trap()';
        return "  call void @llvm.trap()\n  unreachable\n";
    }

    /**
     * The shared head of an inline typed-array access: load the buffer handle
     * out of `$obj`, test `$idx` against its length, and leave the data
     * pointer in `$data` and the in-range bit in `$inb`. A null handle (an
     * object whose constructor never ran) reads length 0.
     */
    private function nbufProbe(string $obj, int $off, string $idx, string &$data, string &$inb): string
    {
        $hp = $this->ssa->allocReg();
        $out = '  ' . $hp . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$off . "\n";
        $h = $this->ssa->allocReg();
        $out .= '  ' . $h . ' = load i64, ptr ' . $hp . $this->nbufTbaa(false) . "\n";
        $nz = $this->ssa->allocReg();
        $out .= '  ' . $nz . ' = icmp ne i64 ' . $h . ", 0\n";
        $hptr = $this->ssa->allocReg();
        $out .= '  ' . $hptr . ' = inttoptr i64 ' . $h . " to ptr\n";
        $safe = $this->ssa->allocReg();
        $out .= '  ' . $safe . ' = select i1 ' . $nz . ', ptr ' . $hptr . ", ptr @__mir_zero_word\n";
        $lp = $this->ssa->allocReg();
        $out .= '  ' . $lp . ' = getelementptr inbounds i8, ptr ' . $safe . ', i64 '
              . (string)\Compile\MemoryAbi::BUF_LEN_OFFSET . "\n";
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = load i64, ptr ' . $lp . $this->nbufTbaa(false) . "\n";
        $inb = $this->ssa->allocReg();
        $out .= '  ' . $inb . ' = icmp ult i64 ' . $idx . ', ' . $len . "\n";
        $data = $this->ssa->allocReg();
        $out .= '  ' . $data . ' = getelementptr inbounds i8, ptr ' . $hptr . ', i64 '
              . (string)\Compile\MemoryAbi::BUF_DATA_OFFSET . "\n";
        return $out;
    }

    /**
     * `$a[$i]` on a `Manticore\Ds` typed array held in a local, with a pure
     * int index: a bounds test and a load of the element width, in place. Out
     * of range runs `offsetGet`, which throws php's error. The element is a
     * raw scalar, so nothing is owned. null when the shape does not apply.
     */
    private function emitNbufGet(ArrayAccess_ $aa, \Compile\Mir\MethodCall_ $mc): ?string
    {
        $cls = \ltrim((string)($aa->array->type->class ?? ''), '\\');
        $kind = $this->nbufKindOf($cls);
        if ($kind === 0) { return null; }
        if (!\Compile\Mir\NbufInline::reads($aa->array, $aa->index)) { return null; }
        if (!isset($this->classes[$cls])) { return null; }
        $off = $this->classes[$cls]->propertyOffset('__mcbuf');
        if ($off < 0) { return null; }
        $ty = $this->nbufElemTy($kind);
        $isF = $ty === 'float' || $ty === 'double';
        $resTy = $isF ? 'double' : 'i64';
        $out = $this->nbufEmitReceiver($aa->array);
        $out .= $this->coerceToPtr();
        $obj = $this->lastValue;
        $out .= $this->emitNode($aa->index);
        $out .= $this->coerceToI64();
        $idx = $this->lastValue;
        $data = '';
        $inb = '';
        $out .= $this->nbufProbe($obj, $off, $idx, $data, $inb);
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . ' = alloca ' . $resTy . "\n";
        $fastL = $this->ssa->allocLabel('nbuf.fast');
        $slowL = $this->ssa->allocLabel('nbuf.slow');
        $endL = $this->ssa->allocLabel('nbuf.end');
        $out .= '  br i1 ' . $inb . ', label %' . $fastL . ', label %' . $slowL . "\n";
        $out .= $fastL . ":\n";
        $v = $this->ssa->allocReg();
        if ($ty === '') {
            $wi = $this->ssa->allocReg();
            $out .= '  ' . $wi . ' = lshr i64 ' . $idx . ", 6\n";
            $wp = $this->ssa->allocReg();
            $out .= '  ' . $wp . ' = getelementptr inbounds i64, ptr ' . $data . ', i64 ' . $wi . "\n";
            $wv = $this->ssa->allocReg();
            $out .= '  ' . $wv . ' = load i64, ptr ' . $wp . $this->nbufTbaa(true) . "\n";
            $bi = $this->ssa->allocReg();
            $out .= '  ' . $bi . ' = and i64 ' . $idx . ", 63\n";
            $sh = $this->ssa->allocReg();
            $out .= '  ' . $sh . ' = lshr i64 ' . $wv . ', ' . $bi . "\n";
            $out .= '  ' . $v . ' = and i64 ' . $sh . ", 1\n";
        } else {
            $ep = $this->ssa->allocReg();
            $out .= '  ' . $ep . ' = getelementptr inbounds ' . $ty . ', ptr ' . $data . ', i64 ' . $idx . "\n";
            if ($ty === 'i64' || $ty === 'double') {
                $out .= '  ' . $v . ' = load ' . $ty . ', ptr ' . $ep . $this->nbufTbaa(true) . "\n";
            } else {
                $raw = $this->ssa->allocReg();
                $out .= '  ' . $raw . ' = load ' . $ty . ', ptr ' . $ep . $this->nbufTbaa(true) . "\n";
                $signed = $kind === \Compile\MemoryAbi::BUF_KIND_I8 || $kind === \Compile\MemoryAbi::BUF_KIND_I16
                    || $kind === \Compile\MemoryAbi::BUF_KIND_I32;
                $ext = $ty === 'float' ? 'fpext' : ($signed ? 'sext' : 'zext');
                $out .= '  ' . $v . ' = ' . $ext . ' ' . $ty . ' ' . $raw . ' to ' . $resTy . "\n";
            }
        }
        $out .= '  store ' . $resTy . ' ' . $v . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $slowL . ":\n";
        $out .= $this->emitMethodCall($mc);
        $out .= $this->nbufNoReturn();
        $out .= $endL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load ' . $resTy . ', ptr ' . $slot . "\n";
        $this->lastValue = $r;
        $this->lastValueType = $resTy;
        return $out;
    }

    /**
     * `$a[$i] = $v` on a `Manticore\Ds` typed array held in a local, with a
     * pure int index and a pure value of the element's own type: bounds test,
     * the range test of a narrow int kind, and a store of the element width.
     * A failed test runs `offsetSet` — which re-evaluates `$v` (hence pure)
     * and throws php's error. null when the shape does not apply.
     */
    /** Whether `$value`'s static type is the element type of buffer kind
     *  `$kind`, so an inline store needs no coercion. */
    private function nbufValueFits(int $kind, Node $value): bool
    {
        $ty = $this->nbufElemTy($kind);
        $vk = $value->type->kind;
        if ($ty === '') { return $vk === Type::KIND_BOOL; }
        if ($ty === 'float' || $ty === 'double') { return $vk === Type::KIND_FLOAT || $vk === Type::KIND_INT; }
        return $vk === Type::KIND_INT;
    }

    /** ANDs the range test of a narrow int kind into `$ok` ('' = no test yet). */
    private function nbufRangeTest(int $kind, string $val, string &$ok): string
    {
        $out = '';
        $lo = 0;
        $hi = 0;
        if ($kind === \Compile\MemoryAbi::BUF_KIND_I8) { $lo = -128; $hi = 127; }
        elseif ($kind === \Compile\MemoryAbi::BUF_KIND_I16) { $lo = -32768; $hi = 32767; }
        elseif ($kind === \Compile\MemoryAbi::BUF_KIND_I32) { $lo = -2147483648; $hi = 2147483647; }
        elseif ($kind === \Compile\MemoryAbi::BUF_KIND_U8) { $hi = 255; }
        elseif ($kind === \Compile\MemoryAbi::BUF_KIND_U16) { $hi = 65535; }
        elseif ($kind === \Compile\MemoryAbi::BUF_KIND_U32) { $hi = 4294967295; }
        if ($hi !== 0) {
            // One unsigned compare: (v - lo) <= (hi - lo).
            $sh = $this->ssa->allocReg();
            $out .= '  ' . $sh . ' = sub i64 ' . $val . ', ' . (string)$lo . "\n";
            $fit = $this->ssa->allocReg();
            $out .= '  ' . $fit . ' = icmp ule i64 ' . $sh . ', ' . (string)($hi - $lo) . "\n";
            if ($ok === '') { $ok = $fit; return $out; }
            $both = $this->ssa->allocReg();
            $out .= '  ' . $both . ' = and i1 ' . $ok . ', ' . $fit . "\n";
            $ok = $both;
        }
        return $out;
    }

    /** Stores `$val` (i64, or double for a float kind) into element `$idx`. */
    private function nbufStore(int $kind, string $data, string $idx, string $val): string
    {
        $ty = $this->nbufElemTy($kind);
        $out = '';
        if ($ty === '') {
            $wi = $this->ssa->allocReg();
            $out .= '  ' . $wi . ' = lshr i64 ' . $idx . ", 6\n";
            $wp = $this->ssa->allocReg();
            $out .= '  ' . $wp . ' = getelementptr inbounds i64, ptr ' . $data . ', i64 ' . $wi . "\n";
            $wv = $this->ssa->allocReg();
            $out .= '  ' . $wv . ' = load i64, ptr ' . $wp . $this->nbufTbaa(true) . "\n";
            $bi = $this->ssa->allocReg();
            $out .= '  ' . $bi . ' = and i64 ' . $idx . ", 63\n";
            $mask = $this->ssa->allocReg();
            $out .= '  ' . $mask . ' = shl i64 1, ' . $bi . "\n";
            $inv = $this->ssa->allocReg();
            $out .= '  ' . $inv . ' = xor i64 ' . $mask . ", -1\n";
            $on = $this->ssa->allocReg();
            $out .= '  ' . $on . ' = or i64 ' . $wv . ', ' . $mask . "\n";
            $offw = $this->ssa->allocReg();
            $out .= '  ' . $offw . ' = and i64 ' . $wv . ', ' . $inv . "\n";
            $nzv = $this->ssa->allocReg();
            $out .= '  ' . $nzv . ' = icmp ne i64 ' . $val . ", 0\n";
            $nw = $this->ssa->allocReg();
            $out .= '  ' . $nw . ' = select i1 ' . $nzv . ', i64 ' . $on . ', i64 ' . $offw . "\n";
            $out .= '  store i64 ' . $nw . ', ptr ' . $wp . $this->nbufTbaa(true) . "\n";
        } else {
            $ep = $this->ssa->allocReg();
            $out .= '  ' . $ep . ' = getelementptr inbounds ' . $ty . ', ptr ' . $data . ', i64 ' . $idx . "\n";
            if ($ty === 'i64' || $ty === 'double') {
                $out .= '  store ' . $ty . ' ' . $val . ', ptr ' . $ep . $this->nbufTbaa(true) . "\n";
            } else {
                $nv = $this->ssa->allocReg();
                $out .= '  ' . $nv . ' = ' . ($ty === 'float' ? 'fptrunc double ' : 'trunc i64 ') . $val . ' to ' . $ty . "\n";
                $out .= '  store ' . $ty . ' ' . $nv . ', ptr ' . $ep . $this->nbufTbaa(true) . "\n";
            }
        }
        return $out;
    }

    private function emitNbufSet(Node $arr, Node $index, Node $value, \Compile\Mir\MethodCall_ $mc): ?string
    {
        $cls = \ltrim((string)($arr->type->class ?? ''), '\\');
        $kind = $this->nbufKindOf($cls);
        if ($kind === 0) { return null; }
        if ($index->type->kind !== Type::KIND_INT) { return null; }
        if (!\Compile\Mir\NbufInline::pureReceiver($arr) || !$this->pureIntExpr($index) || !$this->nbufPureExpr($value)) { return null; }
        $ty = $this->nbufElemTy($kind);
        $isF = $ty === 'float' || $ty === 'double';
        if (!$this->nbufValueFits($kind, $value)) { return null; }
        if (!isset($this->classes[$cls])) { return null; }
        $off = $this->classes[$cls]->propertyOffset('__mcbuf');
        if ($off < 0) { return null; }
        $out = $this->nbufEmitReceiver($arr);
        $out .= $this->coerceToPtr();
        $obj = $this->lastValue;
        $out .= $this->emitNode($index);
        $out .= $this->coerceToI64();
        $idx = $this->lastValue;
        $out .= $this->emitNode($value);
        $out .= $isF ? $this->coerceTo('double') : $this->coerceToI64();
        $val = $this->lastValue;
        $data = '';
        $ok = '';
        $out .= $this->nbufProbe($obj, $off, $idx, $data, $ok);
        $out .= $this->nbufRangeTest($kind, $val, $ok);
        $fastL = $this->ssa->allocLabel('nbufset.fast');
        $slowL = $this->ssa->allocLabel('nbufset.slow');
        $endL = $this->ssa->allocLabel('nbufset.end');
        $out .= '  br i1 ' . $ok . ', label %' . $fastL . ', label %' . $slowL . "\n";
        $out .= $fastL . ":\n";
        $out .= $this->nbufStore($kind, $data, $idx, $val);
        $out .= '  br label %' . $endL . "\n";
        $out .= $slowL . ":\n";
        $out .= $this->emitMethodCall($mc);
        $out .= $this->nbufNoReturn();
        $out .= $endL . ":\n";
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `$a[] = $v` on a `Manticore\Ds` typed array, with a pure value of the
     * element's own type: while the buffer has room (length below capacity)
     * and the value fits, a store at the length and a length bump, in place.
     * A full buffer, a value out of range or a missing buffer runs
     * `offsetSet(null, $v)`, which grows or throws. null when the shape does
     * not apply.
     */
    private function emitNbufAppend(Node $arr, Node $value, \Compile\Mir\MethodCall_ $mc): ?string
    {
        $cls = \ltrim((string)($arr->type->class ?? ''), '\\');
        $kind = $this->nbufKindOf($cls);
        if ($kind === 0) { return null; }
        if (!\Compile\Mir\NbufInline::pureReceiver($arr) || !$this->nbufPureExpr($value)) { return null; }
        if (!$this->nbufValueFits($kind, $value)) { return null; }
        if (!isset($this->classes[$cls])) { return null; }
        $off = $this->classes[$cls]->propertyOffset('__mcbuf');
        if ($off < 0) { return null; }
        $ty = $this->nbufElemTy($kind);
        $out = $this->nbufEmitReceiver($arr);
        $out .= $this->coerceToPtr();
        $obj = $this->lastValue;
        $out .= $this->emitNode($value);
        $out .= ($ty === 'float' || $ty === 'double') ? $this->coerceTo('double') : $this->coerceToI64();
        $val = $this->lastValue;
        $hp = $this->ssa->allocReg();
        $out .= '  ' . $hp . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$off . "\n";
        $h = $this->ssa->allocReg();
        $out .= '  ' . $h . ' = load i64, ptr ' . $hp . $this->nbufTbaa(false) . "\n";
        $nz = $this->ssa->allocReg();
        $out .= '  ' . $nz . ' = icmp ne i64 ' . $h . ", 0\n";
        $hptr = $this->ssa->allocReg();
        $out .= '  ' . $hptr . ' = inttoptr i64 ' . $h . " to ptr\n";
        $haveL = $this->ssa->allocLabel('nbufapp.have');
        $fastL = $this->ssa->allocLabel('nbufapp.fast');
        $slowL = $this->ssa->allocLabel('nbufapp.slow');
        $endL = $this->ssa->allocLabel('nbufapp.end');
        $out .= '  br i1 ' . $nz . ', label %' . $haveL . ', label %' . $slowL . "\n";
        $out .= $haveL . ":\n";
        $lp = $this->ssa->allocReg();
        $out .= '  ' . $lp . ' = getelementptr inbounds i8, ptr ' . $hptr . ', i64 '
              . (string)\Compile\MemoryAbi::BUF_LEN_OFFSET . "\n";
        $len = $this->ssa->allocReg();
        $out .= '  ' . $len . ' = load i64, ptr ' . $lp . $this->nbufTbaa(false) . "\n";
        $cp = $this->ssa->allocReg();
        $out .= '  ' . $cp . ' = getelementptr inbounds i8, ptr ' . $hptr . ', i64 '
              . (string)\Compile\MemoryAbi::BUF_CAP_OFFSET . "\n";
        $cap = $this->ssa->allocReg();
        $out .= '  ' . $cap . ' = load i64, ptr ' . $cp . $this->nbufTbaa(false) . "\n";
        $ok = $this->ssa->allocReg();
        $out .= '  ' . $ok . ' = icmp ult i64 ' . $len . ', ' . $cap . "\n";
        $out .= $this->nbufRangeTest($kind, $val, $ok);
        $out .= '  br i1 ' . $ok . ', label %' . $fastL . ', label %' . $slowL . "\n";
        $out .= $fastL . ":\n";
        $data = $this->ssa->allocReg();
        $out .= '  ' . $data . ' = getelementptr inbounds i8, ptr ' . $hptr . ', i64 '
              . (string)\Compile\MemoryAbi::BUF_DATA_OFFSET . "\n";
        $out .= $this->nbufStore($kind, $data, $len, $val);
        $nl = $this->ssa->allocReg();
        $out .= '  ' . $nl . ' = add i64 ' . $len . ", 1\n";
        $out .= '  store i64 ' . $nl . ', ptr ' . $lp . $this->nbufTbaa(false) . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $slowL . ":\n";
        $out .= $this->emitMethodCall($mc);
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    /** A local, a constant, or `+`/`-` over them: safe to evaluate twice. */
    private function pureIntExpr(Node $n): bool
    {
        return \Compile\Mir\NbufInline::pureInt($n);
    }

    /** Set by `??` around its presence test on a string base; read and cleared
     *  by the isset arm ({@see coerceStrOffset} 'coalesce'). */
    private bool $strOffsetCoalesce = false;

    /** @var array{node: ArrayAccess_, arr: string, key: string, word: string}|null */
    private ?array $coalescePre = null;
    /** The address register of the last {@see emitLookupWord} probe. */
    private string $lookupAddr = '';
    /** The array register of the last {@see emitLookupWord} probe. */
    private string $lookupArr = '';

    /** Set by {@see emitStrOffsetBase} for the probe string fetch it is about to
     *  emit; read and cleared at the top of that fetch. */
    private bool $strOffsetSpine = false;

    /**
     * The base of a string-offset access. When it is itself a PROBE string
     * fetch (`isset($s['1x'][0])`, `$s['x'][0] ?? d`), php makes that inner
     * fetch in IS mode — the `??` rules, not isset's: `"1x"` warns (so throws
     * here), a non-numeric key is absent.
     */
    private function emitStrOffsetBase(Node $base): string
    {
        if ($base instanceof ArrayAccess_ && $base->probe
            && $base->array->type->kind === Type::KIND_STRING) {
            $this->strOffsetSpine = true;
        }
        $out = $this->emitNode($base);
        $this->strOffsetSpine = false;
        return $out;
    }

    /**
     * The just-emitted `$index` as a string byte OFFSET (a machine int), by
     * php's rules for a string offset. A CELL index — an `int|false` strpos
     * result carried into arithmetic, a local a loop or a join promoted to a
     * cell — must leave its box: its NaN bits read as an i64 are a vast offset.
     * An inline int cell unboxes in place; any other cell, and a STRING index,
     * goes to the prelude ({@see __mir_str_offset}): a numeric string is its
     * int, a non-numeric one php's TypeError. $mode 'isset' (isset, empty, a
     * probe read) maps a key php cannot use to an offset no string has, so the
     * isset helper answers false instead of throwing; 'coalesce' (the presence
     * test of `??`) does that only for a non-numeric string and throws for the
     * rest, as php does. A float truncates.
     */
    private function coerceStrOffset(Node $index, string $mode): string
    {
        $k = $index->type->kind;
        if ($k === Type::KIND_STRING) {
            $out = $this->coerceToPtr();
            $out .= $this->boxToCell(Type::string_());
            return $out . $this->strOffsetViaPrelude($mode);
        }
        // A float / bool / null offset is read and written after php's `String offset
        // cast occurred` warning — thrown here — while isset / empty / `??` cast.
        if (($k === Type::KIND_FLOAT || $k === Type::KIND_BOOL || $k === Type::KIND_NULL) && $mode === 'read') {
            $out = $this->boxToCell($index->type);
            return $out . $this->strOffsetViaPrelude($mode);
        }
        if ($k !== Type::KIND_CELL) {
            if ($this->lastValueType === 'double') { return $this->coerceTo('i64'); }
            return $this->coerceToI64();
        }
        $out = $this->coerceToI64();
        $this->rt->needsTagged = true;
        if ($this->rt->needsRefCells) {
            $dr = $this->ssa->allocReg();
            $out .= '  ' . $dr . ' = call i64 @__manticore_deref(i64 ' . $this->lastValue . ")\n";
            $this->lastValue = $dr;
        }
        $cell = $this->lastValue;
        // 0xFFF1 in the top 16 bits = an inline int (the `__manticore_box_int` tag).
        $hi = $this->ssa->allocReg();
        $out .= '  ' . $hi . ' = lshr i64 ' . $cell . ", 48\n";
        $isInt = $this->ssa->allocReg();
        $out .= '  ' . $isInt . ' = icmp eq i64 ' . $hi . ", 65521\n";
        $intL = $this->ssa->allocLabel('soff.int');
        $slowL = $this->ssa->allocLabel('soff.slow');
        $endL = $this->ssa->allocLabel('soff.end');
        $out .= '  br i1 ' . $isInt . ', label %' . $intL . ', label %' . $slowL . "\n";
        $out .= $intL . ":\n";
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = shl i64 ' . $cell . ", 16\n";
        $iv = $this->ssa->allocReg();
        $out .= '  ' . $iv . ' = ashr i64 ' . $sh . ", 16\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $slowL . ":\n";
        $this->lastValue = $cell;
        $out .= $this->strOffsetViaPrelude($mode);
        $sv = $this->lastValue;
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = phi i64 [ ' . $iv . ', %' . $intL . ' ], [ ' . $sv . ', %' . $slowL . " ]\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** `lastValue` (a cell word) through the prelude's string-offset decode. A
     *  prelude fn takes and returns i64 words ({@see __mir_shape_type_error}). */
    private function strOffsetViaPrelude(string $mode): string
    {
        $fn = 'manticore___mir_str_offset';
        if ($mode === 'isset') { $fn = 'manticore___mir_str_offset_isset_key'; }
        if ($mode === 'coalesce') { $fn = 'manticore___mir_str_offset_coalesce_key'; }
        $r = $this->ssa->allocReg();
        $out = '  ' . $r . ' = call i64 @' . $fn . '(i64 ' . $this->lastValue . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * An object or array used as the key of an ARRAY: php throws TypeError
     * ("Cannot access offset of type E on array"); the key words would otherwise
     * be hashed as ints. The key is evaluated first, as php does.
     */
    private function illegalOffsetThrow(Node $base, Node $idx): ?string
    {
        if ($base->type->kind !== Type::KIND_ARRAY
            || ($idx->type->kind !== Type::KIND_OBJ && $idx->type->kind !== Type::KIND_ARRAY)) { return null; }
        $t = $idx->type->kind === Type::KIND_OBJ ? ($idx->type->class ?? 'object') : 'array';
        $out = $this->emitNode($idx);
        $out .= $this->emitThrowIf('true', 'TypeError', 'Cannot access offset of type ' . $t . ' on array');
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitStoreElement(StoreElement $n): string
    {
        $se = $n;
        $bad = $this->illegalOffsetThrow($se->array, $se->index);
        if ($bad !== null) { return $bad; }
        // `$s[$i] = $c` on a string → set byte $i to $c's first byte and write
        // the new string back into the base. Growing past the end pads with
        // spaces; negative $i counts from the end (all in the helper). The `[]`
        // append form is a PHP error on strings, so it stays out of this path.
        if ($se->array->type->kind === Type::KIND_STRING
            && $se->index->kind !== Node::KIND_NULL_CONST
            && $se->value->type->kind === Type::KIND_STRING) {
            $out = $this->emitNode($se->array);
            $out .= $this->coerceToPtr();
            $base = $this->lastValue;
            $out .= $this->emitNode($se->index);
            $out .= $this->coerceStrOffset($se->index, 'read');
            $idx = $this->lastValue;
            $out .= $this->emitNode($se->value);
            $out .= $this->coerceToPtr();
            $chs = $this->lastValue;
            $nw = $this->ssa->allocReg();
            $out .= '  ' . $nw . ' = call ptr @__mir_str_set_char(ptr ' . $base
                  . ', i64 ' . $idx . ', ptr ' . $chs . ")\n";
            $out .= $this->vecWriteBack($se->array, $nw, false);
            $this->lastValue = $nw;
            $this->lastValueType = 'ptr';
            return $out;
        }
        // The same write through a CELL local (an untyped parameter): the base
        // holds a string or an array only at run time, and the array store path
        // it always took treated a string as a buffer header — SIGBUS in
        // polyfill-mbstring's `$s[--$nlen] = $uchr[--$ulen]`. Classify by tag;
        // a string takes the byte write and is boxed back into the slot.
        if ($se->array->type->kind === Type::KIND_CELL
            && $se->index->kind !== Node::KIND_NULL_CONST
            && $se->array->kind === Node::KIND_LOAD_LOCAL
            && isset($this->locals->slots[$se->array->name])
            && !isset($this->locals->refLocals[$se->array->name])
            && !isset($this->locals->globalBacked[$se->array->name])
            && ($se->value->type->kind === Type::KIND_STRING || $se->value->type->kind === Type::KIND_CELL)) {
            $slot = $this->locals->slots[$se->array->name];
            $cur = $this->ssa->allocReg();
            $out = '  ' . $cur . ' = load i64, ptr ' . $slot . "\n";
            $out .= $this->cellTagIr($cur);
            $isStr = $this->ssa->allocReg();
            $out .= '  ' . $isStr . ' = icmp eq i64 ' . $this->cellTagReg . ", 4\n";
            $strL = $this->ssa->allocLabel('cellstr.set');
            $arrL = $this->ssa->allocLabel('cellstr.arr');
            $endL = $this->ssa->allocLabel('cellstr.end');
            $out .= '  br i1 ' . $isStr . ', label %' . $strL . ', label %' . $arrL . "\n";
            $out .= $strL . ":\n";
            $bp = $this->ssa->allocReg();
            $out .= '  ' . $bp . ' = and i64 ' . $cur . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $base = $this->ssa->allocReg();
            $out .= '  ' . $base . ' = inttoptr i64 ' . $bp . " to ptr\n";
            $out .= $this->emitNode($se->index);
            // A CELL index (`$s[$i + $j]` over erased locals) is a tagged word;
            // read raw it was a vast offset and the write fell off the string
            // (symfony's Normalizer::decompose then looped forever).
            $out .= $this->coerceStrOffset($se->index, 'read');
            $idx = $this->lastValue;
            $out .= $this->emitNode($se->value);
            if ($se->value->type->kind === Type::KIND_CELL) {
                $out .= $this->coerceToI64();
                $out .= $this->unboxCellToType(Type::string_());
            }
            $out .= $this->coerceToPtr();
            $chs = $this->lastValue;
            $nw = $this->ssa->allocReg();
            $out .= '  ' . $nw . ' = call ptr @__mir_str_set_char(ptr ' . $base
                  . ', i64 ' . $idx . ', ptr ' . $chs . ")\n";
            $this->lastValue = $nw;
            $this->lastValueType = 'ptr';
            $out .= $this->boxToCell(Type::string_());
            $out .= $this->coerceToI64();
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $arrL . ":\n";
            $out .= $this->emitStoreElementErased($se);
            $out .= '  br label %' . $endL . "\n";
            $out .= $endL . ":\n";
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($se->array->kind === Node::KIND_ARRAY_ACCESS && $this->isIndirectModifiable($se->array)) {
            return $this->emitIndirectElementStore($se);
        }
        // `$obj[$k] = $v` / `$obj[] = $v` on an ArrayAccess object →
        // `$obj->offsetSet($k, $v)`. The append form `$obj[]=` already lowered
        // its index to a NullConst, so `$se->index` is the right key as-is.
        if ($se->array->type->kind === Type::KIND_OBJ
            && $this->isArrayAccessClass($se->array->type->class ?? '')) {
            $mc = new \Compile\Mir\MethodCall_($se->array, 'offsetSet', [$this->keyAsWritten($se->array, $se->index), $se->value], Type::void());
            // A value the binding's claim does not provably hold goes through the
            // erased thunk (a check), not the inline store.
            $claimed = ResolveOverloads::claimRoute($mc, $this->claimedFns, $this->classes) !== '';
            $fast = $claimed ? null : ($se->index->kind === Node::KIND_NULL_CONST
                ? $this->emitNbufAppend($se->array, $se->value, $mc)
                : $this->emitNbufSet($se->array, $se->index, $se->value, $mc));
            if ($fast !== null) { return $fast . $this->offsetSetResult($se); }
            if (!$this->offsetSetValueIsReadable($se->value)
                && $this->offsetSetValueIsScalar($se->value) && $this->offsetSetOperandsScalar($se)) {
                $mark = \count($this->preEvalNodes);
                $out = '';
                if (!$this->offsetSetKeyIsQuiet($se->index)) {
                    $out .= $this->emitNode($se->index);
                    $this->preEvalNodes[] = $se->index;
                    $this->preEvalRegs[] = $this->lastValue;
                    $this->preEvalTypes[] = $this->lastValueType;
                }
                $out .= $this->emitNode($se->value);
                $this->preEvalNodes[] = $se->value;
                $this->preEvalRegs[] = $this->lastValue;
                $this->preEvalTypes[] = $this->lastValueType;
                $reg = $this->lastValue;
                $type = $this->lastValueType;
                $out .= $this->emitMethodCall($mc);
                $this->popPreEval($mark);
                $this->lastValue = $reg;
                $this->lastValueType = $type;
                return $out;
            }
            return $this->emitMethodCall($mc) . $this->offsetSetResult($se);
        }
        return $this->emitStoreElementErased($se);
    }

    /**
     * `$map[$k][$j] = $v` where `$map` is a WeakMap / ArrayObject: php lets the
     * write reach INTO the element (`offsetGet` hands out the stored array by
     * reference). The ordinary store wrote through the cell `offsetGet`
     * answered — a copy at best, and a corrupt array at worst. True only for a
     * side-effect-free object and key, since both are evaluated twice.
     */
    private function isIndirectModifiable(Node $access): bool
    {
        $base = $access->array;
        if ($base->type->kind !== Type::KIND_OBJ) { return false; }
        $cls = \ltrim($base->type->class ?? '', '\\');
        if ($cls !== 'WeakMap' && $cls !== 'ArrayObject' && $cls !== 'ArrayIterator') { return false; }
        return $this->indirectOperandIsPure($base) && $this->indirectOperandIsPure($access->index);
    }

    private function indirectOperandIsPure(Node $n): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_LOAD_LOCAL || $k === Node::KIND_STRING_CONST || $k === Node::KIND_INT_CONST
            || $k === Node::KIND_STATIC_PROP) { return true; }
        if ($k === Node::KIND_PROPERTY_ACCESS) { return $this->indirectOperandIsPure($n->object); }
        return false;
    }

    private function emitIndirectElementStore(\Compile\Mir\StoreElement $se): string
    {
        $access = $se->array;
        $tag = \substr($this->ssa->allocReg(), 2);
        $tmp = '__nwm' . $tag;
        // The value is the expression's result and may call: evaluate it once, up front.
        $mark = \count($this->preEvalNodes);
        $out = $this->emitNode($se->value);
        $this->preEvalNodes[] = $se->value;
        $this->preEvalRegs[] = $this->lastValue;
        $this->preEvalTypes[] = $this->lastValueType;
        $vReg = $this->lastValue;
        $vType = $this->lastValueType;
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $this->locals->slots[$tmp] = $slot;
        $cell = Type::cell();
        // tmp = $map[$k]  (offsetGet, a counted cell). ArrayObject / ArrayIterator fetch for
        // WRITING through their own `__mcGetW`: a missing element is created, not a read (#718).
        if (\ltrim($access->array->type->class ?? '', '\\') !== 'WeakMap') {
            $out .= $this->emitNode(new \Compile\Mir\MethodCall_($access->array, '__mcGetW',
                [$this->keyAsWritten($access->array, $access->index)], $cell));
        } else {
            $out .= $this->emitNode($access);
        }
        $out .= $this->coerceToI64();
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
        // tmp[$j] = $v  — copy-on-write against the map's own reference
        $inner = new \Compile\Mir\StoreElement(new \Compile\Mir\LoadLocal($tmp, $cell), $se->index, $se->value, $se->type);
        $out .= $this->emitNode($inner);
        // $map[$k] = tmp  (offsetSet), then give tmp's own count back
        $set = new \Compile\Mir\StoreElement($access->array, $access->index, new \Compile\Mir\LoadLocal($tmp, $cell), $cell);
        $out .= $this->emitNode($set);
        $cv = $this->ssa->allocReg();
        $out .= '  ' . $cv . ' = load i64, ptr ' . $slot . "\n";
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out .= '  call void @__mir_cell_drop(i64 ' . $cv . ")\n";
        $this->popPreEval($mark);
        $this->lastValue = $vReg;
        $this->lastValueType = $vType;
        return $out;
    }

    /** A value `offsetSet` may be followed by a second read of: a local, a constant, pure arithmetic over them. */
    private function offsetSetValueIsReadable(Node $v): bool
    {
        $k = $v->kind;
        return $k === Node::KIND_STRING_CONST || $k === Node::KIND_NULL_CONST || $this->nbufPureExpr($v);
    }

    private function offsetSetValueIsScalar(Node $v): bool
    {
        $k = $v->type->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL;
    }

    private function offsetSetKeyIsQuiet(Node $k): bool
    {
        return $k->kind === Node::KIND_NULL_CONST || $k->kind === Node::KIND_STRING_CONST || $this->nbufPureExpr($k);
    }

    /** A side-effect-free receiver and a key that is quiet or an unowned scalar: both may be evaluated ahead of the call. */
    private function offsetSetOperandsScalar(StoreElement $se): bool
    {
        return $this->nbufPureExpr($se->array)
            && ($this->offsetSetKeyIsQuiet($se->index) || $this->offsetSetValueIsScalar($se->index));
    }

    /** `$o[$k] = $v` as an expression is `$v`, not what `offsetSet` returned: read a readable value again after the call. */
    private function offsetSetResult(StoreElement $se): string
    {
        if (!$this->offsetSetValueIsReadable($se->value)) {
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return '';
        }
        return $this->emitNode($se->value);
    }
    /** An erased base that can be tested for "is an object" and then re-evaluated by the arm
     *  that runs: a plain local, or a property chain over one (loads only, no side effects). */
    private function erasedBaseMayBeObject(Node $b): bool
    {
        $bk = $b->type->kind;
        if (($bk !== Type::KIND_CELL && $bk !== Type::KIND_UNKNOWN) || !$this->moduleHasArrayAccess()) { return false; }
        return $this->reevaluableBase($b);
    }

    private function reevaluableBase(Node $b): bool
    {
        if ($b->kind === Node::KIND_PROPERTY_ACCESS) { return $this->reevaluableBase($b->object); }
        return $b->kind === Node::KIND_LOAD_LOCAL
            && isset($this->locals->slots[$b->name])
            && !isset($this->locals->refLocals[$b->name])
            && !isset($this->locals->globalBacked[$b->name]);
    }

    private string $objTestReg = '';

    /** IR testing the NaN-box tag of erased base `$b` for an object; the i1 lands in {@see $objTestReg}. */
    private function erasedBaseObjTest(Node $b): string
    {
        if ($b->kind === Node::KIND_LOAD_LOCAL) {
            $cur = $this->ssa->allocReg();
            $out = '  ' . $cur . ' = load i64, ptr ' . $this->locals->slots[$b->name] . "\n";
        } else {
            $out = $this->emitNode($b);
            $out .= $this->coerceToI64();
            $cur = $this->lastValue;
        }
        $out .= $this->cellTagIr($cur);
        $this->objTestReg = $this->ssa->allocReg();
        $out .= '  ' . $this->objTestReg . ' = icmp eq i64 ' . $this->cellTagReg . ', '
            . (string)\Compile\MemoryAbi::CELL_TAG_OBJ . "\n";
        return $out;
    }

    /**
     * `$erased[$k] = $v` — the array store, behind one test when the base is
     * a cell local (or property of one) that may hold an ArrayAccess object at run time: an object
     * (tag 8) is `$base->offsetSet($k, $v)` on its runtime class. The array
     * store took the object for a buffer header and wrote through it (SIGBUS).
     * Each arm evaluates the key and the value once; only one arm runs.
     */
    private function emitStoreElementErased(StoreElement $se): string
    {
        if (!$this->erasedBaseMayBeObject($se->array)) {
            return $this->emitStoreElementUnified($se);
        }
        // The store is also an EXPRESSION (`return $this->cache[$k] = $v;`): its value must be what
        // was assigned, not 0. Evaluate the value once into a hidden slot, store from the slot in both
        // arms, and read it back at the end. Only for a pure key (evaluation order) and a value kind
        // whose word survives a trip through an i64 slot.
        $vk = $se->value->type->kind;
        $ik = $se->index->kind;
        $keyPure = $ik === Node::KIND_NULL_CONST || $ik === Node::KIND_INT_CONST
            || $ik === Node::KIND_STRING_CONST || $ik === Node::KIND_LOAD_LOCAL;
        // A pre-evaluated value already IS the expression's result (its owner answers it), and the
        // store consumes it as is.
        if ($keyPure && !$this->isPreEvaluated($se->value) && ($vk === Type::KIND_STRING || $vk === Type::KIND_INT || $vk === Type::KIND_BOOL
            || $vk === Type::KIND_CELL || $vk === Type::KIND_OBJ)) {
            $hname = '__ses' . \str_replace('%', '', (string)$this->ssa->allocReg());
            $hslot = $this->ssa->allocReg();
            $this->locals->slots[$hname] = $hslot;
            $pre = $this->localVarSlot($hslot);
            $pre .= $this->emitNode($se->value);
            // A fresh value is owned by the slot; the arms store a BORROW of it (and count their own).
            $drop = $vk === Type::KIND_STRING && $this->isFreshStringTemp($se->value) ? 'str'
                : ($vk === Type::KIND_CELL && $this->isFreshCellTemp($se->value) ? 'cell' : '');
            $pre .= $this->coerceToI64();
            $pre .= '  store i64 ' . $this->lastValue . ', ptr ' . $hslot . "\n";
            $hload = new \Compile\Mir\LoadLocal($hname, $se->value->type);
            $inner = $this->emitStoreElementErasedArms(new StoreElement($se->array, $se->index, $hload, $se->type));
            if ($drop !== '') {
                $dv = $this->ssa->allocReg();
                $inner .= '  ' . $dv . ' = load i64, ptr ' . $hslot . "\n" . $this->rcReleaseReg($dv, $drop);
            }
            return $pre . $inner . $this->emitNode($hload);
        }
        return $this->emitStoreElementErasedArms($se);
    }

    private function emitStoreElementErasedArms(StoreElement $se): string
    {
        $out = $this->erasedBaseObjTest($se->array);
        $isObj = $this->objTestReg;
        $objL = $this->ssa->allocLabel('eset.obj');
        $arrL = $this->ssa->allocLabel('eset.arr');
        $endL = $this->ssa->allocLabel('eset.end');
        $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $arrL . "\n";
        $out .= $objL . ":\n";
        $mc = new \Compile\Mir\MethodCall_($se->array, 'offsetSet', [\Compile\Mir\IntConst::asWritten($se->index), $se->value], Type::void());
        $out .= $this->emitMethodCall($mc);
        $out .= '  br label %' . $endL . "\n";
        $out .= $arrL . ":\n";
        $out .= $this->emitStoreElementUnified($se);
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $this->lastValue = '0';
        $this->lastValueType = 'i64';
        return $out;
    }

    private int $hasArrayAccessMemo = 0;

    /** Whether any class of this module implements ArrayAccess. */
    private function moduleHasArrayAccess(): bool
    {
        if ($this->hasArrayAccessMemo === 0) {
            $this->hasArrayAccessMemo = $this->cloneImplementers('ArrayAccess') !== [] ? 1 : 2;
        }
        return $this->hasArrayAccessMemo === 1;
    }

    /**
     * Constant-expr data pointer of the immortal empty-array singleton — the
     * 56-byte header at `@__mir_empty_array + 8` (field 1, past the 8-byte tag),
     * mirroring `__mir_alloc_array_tagged`'s `base + 8`.
     */
    private function emptyArraySingletonPtr(): string
    {
        return 'getelementptr inbounds ({ i64, i64, i64, i64, i64, i64, i64, ptr }, '
             . 'ptr @__mir_empty_array, i64 0, i32 1)';
    }

    /**
     * The VALUE half of an array-LITERAL element, shared by the keyed and
     * unkeyed arms of {@see emitArrayLitUnified} and by both shapes of
     * {@see emitArrayLitDirect}.
     *
     * The literal's answer is NOT {@see emitStoreElemValue}'s: there is no
     * de-cellify (a literal has no pre-existing slot to agree with), and the
     * retain category is the literal's own. Same reason to keep it in one place
     * — a literal element is where a `&` first has to become a storable value.
     *
     * Leaves the value word in {@see elemValReg}.
     */
    /**
     * Whether an array of type `$t` reads back exactly through its element HINT
     * alone, all the way down — scalars, strings, plain objects, cells. An enum
     * element is an ORDINAL that only the deep box turns back into its case, so
     * an array holding one (at any depth) must be rebuilt, not tagged.
     */
    private function hintDecodesExactly(Type $t): bool
    {
        if ($t->fields !== null) {
            foreach ($t->fields as $f) {
                if (!$this->hintDecodesExactly($f)) { return false; }
            }
            return true;
        }
        if ($t->isArray()) { return $t->element === null || $this->hintDecodesExactly($t->element); }
        $k = $t->kind;
        if ($k === Type::KIND_OBJ) { return !$this->isEnumType($t); }
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL
            || $k === Type::KIND_STRING || $k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN
            || $k === Type::KIND_NULL;
    }

    private function emitArrayLitValue(Node $value, bool $cellVals, bool $inShape = false): string
    {
        // A value boxed into a CELL is owned by that cell, and the argument's
        // cell release drops it — nested literals and all. Collecting a nested
        // literal's elements for the call's post-release as well freed them
        // twice (`array_replace_recursive(['x' => ['y' => ['z' => [...]]]], …)`).
        $wasCollect = $this->litElemCollect;
        if ($cellVals) { $this->litElemCollect = false; }
        $out = $this->emitNode($value);
        $this->litElemCollect = $wasCollect;
        $shallow = $cellVals && $inShape && $value->type->isArray()
            && $this->hintDecodesExactly($value->type);
        if ($shallow) {
            // The tag shares the array rather than rebuilding it, so a
            // BORROWED one (a local) needs the co-owner +1 a rebuild never
            // did; an owned producer's +1 transfers ({@see rcRetainByType}).
            $sv = $this->lastValue;
            $st = $this->lastValueType;
            $out .= $this->coerceToI64();
            $out .= $this->rcRetainByType($value, $this->lastValue, null, 2);
            $this->lastValue = $sv;
            $this->lastValueType = $st;
        } elseif ($cellVals) {
            $out .= $this->retainCellPayload($value);
        }
        // A SHAPE field's reader decodes the field word and then takes the
        // field's DECLARED type — `counts: int[]` reads raw ints. The deep box
        // rebuilt the nested array as cells, and `implode($s['counts'])`
        // printed the tagged words. Tag the pointer; the array keeps its repr
        // (and its hint, for an erased reader).
        if ($shallow) {
            $out .= $this->boxToCellShallow($value->type);
        } else {
            $out .= $cellVals ? $this->boxToCell($value->type, $value) : $this->coerceToI64();
        }
        $val = $this->lastValue;
        $ret = '';
        if (!$cellVals) { $ret = $this->rcRetainByType($value, $val, null, 2); $out .= $ret; }
        // An ARRAY element the literal now owns and whose release will never
        // drop it ({@see EmitLlvmBuiltins::$litElemDropRegs}). Only while an
        // ARGUMENT literal is being emitted, and only for a raw element — a
        // cell element is dropped by the veccell release.
        //
        // A literal in ARGUMENT position is handed to the callee BY VALUE, so
        // its elements go with it. The release therefore turns on WHAT THIS
        // REFERENCE TOOK, which the retain above has just answered:
        //
        //   OWNED producer (a call / literal / spread) — no retain: the value
        //     TRANSFERRED its +1 and the literal is its SOLE owner, so the
        //     release is the element's own flavor and frees it completely.
        //     This is the whole of `array_merge($a, $b)`: every value in its
        //     result comes out of the pack and `$out[] = $v` retains each one,
        //     so the argument's own element refs are the ones left over.
        //   BORROWED alias — the retain co-owned the elements too
        //     ({@see arrayRetainFlavor}), and giving them back here MISCOMPILES
        //     THE COMPILER, twice over: `8ab002a` died in
        //     `LowerFns::finishClosure` and the same drop behind a matching
        //     retain died in `LowerFromAst::bareName`, both reading a recycled
        //     string header. The pair looks symmetric in the IR and is not, and
        //     the disagreement is not yet named. BUFFER-ONLY until it is —
        //     one leaked ref per element per call, the safe direction.
        //
        // A plain `vec` / `assoc` flavor is the REPR walk, whose element drop
        // is decided at RUNTIME by bits this literal never stamped; it is not
        // this reference's answer either, so it degrades to buffer-only too.
        if ($this->litElemCollect && \Compile\Debug::$rcPackElem && !$cellVals
            && $value->type->kind === Type::KIND_ARRAY
            && \str_starts_with($val, '%')) {
            $ef = $ret === '' ? $this->discardReleaseFlavor($value->type) : '';
            if ($ef === '' || $ef === 'vec' || $ef === 'assoc') { $ef = 'vecbuf'; }
            // …and only if the CALLEE can take the transfer. A callee whose
            // parameter is a bare `array` co-owns this element with the
            // runtime REPR walk (`__mir_array_retain`), over ownership bits a
            // literal never stamps — so it takes the BUFFER and nothing
            // inside it, while `$out[] = $v` copies the element values out
            // with no reference of their own. Dropping them here freed the
            // strings the callee had just returned: symfony-demo T5 died in
            // `LowerFromAst::lowerArrowFn` retaining a string the erased
            // `array_merge` had handed back out of `collectVars`. The
            // monomorphised clone declares `vec[vec[string]]`, retains with
            // `__mir_array_retain_str`, and IS owed those refs — same source
            // line, two callees, one flavor each.
            $cel = $this->litElemCalleeElem;
            if ($cel === null || $cel->kind === Type::KIND_UNKNOWN) { $ef = 'vecbuf'; }
            $this->litElemDropRegs[] = $val;
            $this->litElemDropFlavors[] = $ef;
        }
        $this->elemValReg = $val;
        return $out;
    }

    private function emitArrayLitUnified(ArrayLit $al): string
    {
        $cellVals = $this->litBoxesValues($al);
        $count = \count($al->elements);
        // A non-escaping scalar array (InferAllocKind → NoRefcount → ApplyMemory
        // Mode → Arena; gated by Debug::$arenaArrays) bump-allocates in the
        // arena and is bulk-freed at frame leave — no malloc/rc/free. Its grow /
        // promote / index ops self-route via the ARRAY_TAG_ARENA tag, and its
        // retain/release bail on that tag, so nothing else in codegen changes.
        $arena = $al->allocKind === \Compile\Mir\AllocationKind::ARENA;
        // An empty non-arena `[]` is the immortal singleton: no alloc, hand back
        // the one shared data ptr. First mutation COWs it (rc=1<<62 > 1 always
        // clones); release never frees it. Arena empties are grown in place under
        // their own tag, so they must NOT alias the shared heap singleton.
        if ($count === 0 && !$arena && \Compile\Debug::$emptyArraySingleton) {
            $this->lastValue = $this->emptyArraySingletonPtr();
            $this->lastValueType = 'ptr';
            return '';
        }
        if (!$arena && !$cellVals && $count > 0 && \Compile\Debug::$emptyArraySingleton) {
            $ishape = $this->litDirectShape($al);
            $imm = $ishape === null ? '' : $this->immortalLitPtr($al, $ishape);
            if ($imm !== '') {
                $this->lastValue = $imm;
                $this->lastValueType = 'ptr';
                return '';
            }
        }
        $allocFn = $arena ? '__mir_array_alloc_arena' : '__mir_array_alloc';
        if ($arena) { $this->rt->needsArena = true; $this->arena->vecAllocated = true; }
        // A literal that carries a string key is hashed the moment its first
        // `set_str` runs — building it packed only to have that first insert
        // promote it costs a second allocation, a copy, and a free. Allocate it
        // hashed up front instead; the end state is identical. An arena literal
        // never gets here (arena needs an int key, {@see InferAllocKind::
        // isArenaEligibleType}), so the two paths cannot collide.
        if (!$arena && $this->litHasStringKey($al)) {
            $allocFn = '__mir_array_alloc_hashed';
        }
        // A literal whose shape is fully known — no spread, and either all
        // elements unkeyed or all keyed by DISTINCT string constants — needs
        // none of the generic insert machinery. set_str linear-scans the entries
        // to see whether the key is already there (it provably is not) and
        // set_int drops the bucket index, re-reads flags and re-checks capacity
        // on every element. Store the entries straight into the buffer the
        // allocation already sized, and write the length once at the end.
        $shape = $arena ? null : $this->litDirectShape($al);
        if ($shape !== null) {
            return $this->emitArrayLitDirect($al, $allocFn, $shape, $cellVals);
        }
        $slot = $this->ssa->allocReg();
        $out  = '  ' . $slot . " = alloca ptr\n";
        $init = $this->ssa->allocReg();
        $out .= '  ' . $init . ' = call ptr @' . $allocFn . '(i64 ' . (string)$count . ")\n";
        $out .= '  store ptr ' . $init . ', ptr ' . $slot . "\n";
        // A spread merges words the literal did not write: describe the buffer
        // BEFORE it, so `__mir_array_spread_into` converts a source whose hint
        // disagrees, and never re-stamp it after — the merge may have
        // cellified it.
        $litHint = $this->elementHintCodeForType($al->type->element);
        $this->unstampedElemCensus($al->type->element, $litHint);
        $hasSpread = false;
        foreach ($al->elements as $el) {
            if ($el->value->kind === Node::KIND_SPREAD) { $hasSpread = true; }
        }
        if ($hasSpread && $litHint !== null) { $out .= $this->emitElemHintStamp($init, $litHint); }
        foreach ($al->elements as $el) {
            if ($el->value->kind === Node::KIND_SPREAD) {
                $out .= $this->emitArraySpreadUnified($slot, $el->value, $cellVals);
                continue;
            }
            if ($el->key !== null) {
                $keyIsString = $el->key->type->kind === Type::KIND_STRING
                    || $el->key->kind === Node::KIND_STRING_CONST;
                // A CELL key (`[key($a) => …]`, a `int|string` value) is
                // classified at run time, as `$a[$k] = …` does: set_int took
                // the tagged word itself as the integer key.
                $keyIsCell = !$keyIsString && $el->key->type->kind === Type::KIND_CELL;
                $out .= $this->emitNode($el->key);
                $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
                $keyReg = $this->lastValue;
                $out .= $this->emitArrayLitValue($el->value, $cellVals, $al->type->isShape());
                $val = $this->elemValReg;
                $cur = $this->ssa->allocReg();
                $out .= '  ' . $cur . ' = load ptr, ptr ' . $slot . "\n";
                $next = $this->ssa->allocReg();
                if ($keyIsCell) {
                    $this->rt->needsCellKey = true;
                    $out .= '  ' . $next . ' = call ptr @__mir_array_set_cell(ptr ' . $cur . ', i64 ' . $keyReg . ', i64 ' . $val . ")\n";
                    $ik = $el->key->kind;
                    if ($ik === Node::KIND_CALL || $ik === Node::KIND_METHOD_CALL
                        || $ik === Node::KIND_STATIC_CALL || $ik === Node::KIND_INVOKE
                        || $ik === Node::KIND_CONCAT || \Compile\Mir\BitOp::mintsFresh($el->key)) {
                        $this->rt->needsRc = true;
                        $this->rt->needsStrRc = true;
                        $out .= '  call void @__mir_cell_drop(i64 ' . $keyReg . ")\n";
                    }
                } elseif ($keyIsString) {
                    $out .= '  ' . $next . ' = call ptr @__mir_array_set_str(ptr ' . $cur . ', ptr ' . $keyReg . ', i64 ' . $val . $this->litKeyHashArgs($el->key) . ")\n";
                    // Release our +1 on a fresh key temp — set_str retained its own
                    // (see the StoreElement path); a literal / local key is untouched.
                    $out .= $this->concatTempRelease($el->key, $keyReg);
                } else {
                    $out .= '  ' . $next . ' = call ptr @__mir_array_set_int(ptr ' . $cur . ', i64 ' . $keyReg . ', i64 ' . $val . ")\n";
                }
                $out .= '  store ptr ' . $next . ', ptr ' . $slot . "\n";
            } else {
                $out .= $this->emitArrayLitValue($el->value, $cellVals, $al->type->isShape());
                $val = $this->elemValReg;
                $cur = $this->ssa->allocReg();
                $out .= '  ' . $cur . ' = load ptr, ptr ' . $slot . "\n";
                $next = $this->ssa->allocReg();
                $out .= '  ' . $next . ' = call ptr @__mir_array_append(ptr ' . $cur . ', i64 ' . $val . ")\n";
                $out .= '  store ptr ' . $next . ', ptr ' . $slot . "\n";
            }
        }
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = load ptr, ptr ' . $slot . "\n";
        // Self-describe a cell-valued literal, and record the element SHAPE for
        // every rc-shaped one (see emitArrayLitDirect).
        if ($cellVals && $count > 0) { $out .= $this->emitReprStamp($res, \Compile\MemoryAbi::ARRAY_REPR_CELL); }
        if ($litHint !== null && $count > 0 && !$hasSpread) { $out .= $this->emitElemHintStamp($res, $litHint); }
        if (!$cellVals && $this->closureLiteral($al)) { $out .= $this->emitReprStamp($res, \Compile\MemoryAbi::ARRAY_REPR_CLO); }
        $this->lastValue = $res;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * A raw literal of closures, every element counted by
     * {@see emitArrayLitValue} (a borrow retained, a fresh one transferred): it
     * owns its closure words ({@see \Compile\MemoryAbi::ARRAY_REPR_CLO}). A
     * spread copies words the literal never counted, so it disqualifies.
     */
    private function closureLiteral(ArrayLit $al): bool
    {
        if (\count($al->elements) === 0) { return false; }
        $el = $al->type->element;
        if ($el === null || !$this->isClosureValueType($el)) { return false; }
        foreach ($al->elements as $e) {
            if ($e->value->kind === Node::KIND_SPREAD) { return false; }
            if (!$this->isClosureValueType($e->value->type)) { return false; }
        }
        return true;
    }

    /**
     * The literal shapes that can be stored straight into the buffer:
     * `'packed'` — every element unkeyed (a list); `'hashed'` — every element
     * keyed by a string CONSTANT, all distinct. Anything else (a spread, an int
     * or dynamic key, a mix, a duplicate key whose last-wins would need the
     * lookup) returns null and takes the generic path.
     */
    private function litDirectShape(ArrayLit $al): ?string
    {
        $n = \count($al->elements);
        if ($n === 0) { return null; }
        $keyed = 0;
        /** @var array<string,bool> $seen */
        $seen = [];
        foreach ($al->elements as $el) {
            if ($el->value->kind === Node::KIND_SPREAD) { return null; }
            if ($el->key === null) { continue; }
            if ($el->key->kind !== Node::KIND_STRING_CONST) { return null; }
            $k = $el->key->value;
            if (isset($seen[$k])) { return null; } // duplicate: last one wins
            $seen[$k] = true;
            $keyed = $keyed + 1;
        }
        if ($keyed === 0) { return 'packed'; }
        if ($keyed === $n) { return 'hashed'; }
        return null;
    }

    /**
     * Emit a known-shape literal as direct entry stores. The buffer comes back
     * from the allocation already big enough for every element (packed: cap =
     * count; hashed: {@see UnifiedArrayRuntime::emitAllocHashed} floors at 4),
     * so nothing here can grow or relocate it and the pointer needs no slot.
     * The length is written once, after the elements.
     */
    private function emitArrayLitDirect(ArrayLit $al, string $allocFn, string $shape, bool $cellVals): string
    {
        $count = \count($al->elements);
        $hdr = \Compile\MemoryAbi::ARRAY_HEADER_SIZE;
        $arr = $this->ssa->allocReg();
        $out  = '  ' . $arr . ' = call ptr @' . $allocFn . '(i64 ' . (string)$count . ")\n";
        $table = $cellVals || $count < self::LIT_TABLE_MIN ? '' : $this->litConstTable($al, $shape);
        if ($table !== '') {
            $bytes = $count * ($shape === 'packed' ? \Compile\MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE
                                                   : \Compile\MemoryAbi::ARRAY_ENTRY_SIZE);
            $dst = $this->ssa->allocReg();
            $out .= '  ' . $dst . ' = getelementptr inbounds i8, ptr ' . $arr . ', i64 ' . (string)$hdr . "\n";
            $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
            $cp = $this->ssa->allocReg();
            $out .= '  ' . $cp . ' = call ptr @memcpy(ptr ' . $dst . ', ptr ' . $table . ', i64 ' . (string)$bytes . ")\n";
        }
        foreach ($al->elements as $i => $el) {
            if ($table !== '') { break; }
            // NOT `$keyReg = null` then a string: a null-union local infers
            // unsoundly under the native self-build (the slot carries a raw
            // payload, and the concat below then prints a POINTER instead of the
            // symbol). Zend hides it completely. Keep the local a plain string.
            $keyReg = '';
            if ($shape === 'hashed') {
                $out .= $this->emitNode($el->key);
                $out .= $this->coerceToPtr();
                $keyReg = $this->lastValue;
            }
            $out .= $this->emitArrayLitValue($el->value, $cellVals, $al->type->isShape());
            $val = $this->elemValReg;
            if ($shape === 'packed') {
                $off = $hdr + $i * \Compile\MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE;
                $p = $this->ssa->allocReg();
                $out .= '  ' . $p . ' = getelementptr inbounds i8, ptr ' . $arr . ', i64 ' . (string)$off . "\n";
                $out .= '  store i64 ' . $val . ', ptr ' . $p . "\n";
                continue;
            }
            // The container owns its keys — the release path drops every hashed
            // string key, so each one is retained here exactly as set_str does.
            $this->rt->needsStrRc = true;
            $out .= '  call void @__mir_rc_retain_str(ptr ' . $keyReg . ")\n";
            $base = $hdr + $i * \Compile\MemoryAbi::ARRAY_ENTRY_SIZE;
            $kp = $this->ssa->allocReg();
            $out .= '  ' . $kp . ' = getelementptr inbounds i8, ptr ' . $arr . ', i64 '
                  . (string)($base + \Compile\MemoryAbi::ARRAY_ENTRY_KIND_OFFSET) . "\n";
            $out .= '  store i64 ' . (string)\Compile\MemoryAbi::ARRAY_KIND_STRING . ', ptr ' . $kp . "\n";
            $keyp = $this->ssa->allocReg();
            $out .= '  ' . $keyp . ' = getelementptr inbounds i8, ptr ' . $arr . ', i64 '
                  . (string)($base + \Compile\MemoryAbi::ARRAY_ENTRY_KEY_OFFSET) . "\n";
            $out .= '  store ptr ' . $keyReg . ', ptr ' . $keyp . "\n";
            $vp = $this->ssa->allocReg();
            $out .= '  ' . $vp . ' = getelementptr inbounds i8, ptr ' . $arr . ', i64 '
                  . (string)($base + \Compile\MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET) . "\n";
            $out .= '  store i64 ' . $val . ', ptr ' . $vp . "\n";
        }
        $out .= '  store i64 ' . (string)$count . ', ptr ' . $arr . "\n"; // length
        if ($shape === 'packed') {
            // A packed array's next implicit int key tracks its length (set_int
            // keeps the two in step) — `$a[] =` on the result must continue from
            // count, not from 0.
            $ni = $this->ssa->allocReg();
            $out .= '  ' . $ni . ' = getelementptr inbounds i8, ptr ' . $arr . ', i64 '
                  . (string)\Compile\MemoryAbi::ARRAY_NEXT_INT_OFFSET . "\n";
            $out .= '  store i64 ' . (string)$count . ', ptr ' . $ni . "\n";
        }
        // A cell-valued literal self-describes its elements (repr CELL), so a
        // release/COW reaching it through the plain repr helper — e.g. this
        // record nested in an erased `vec[unknown]` — still drops its boxed
        // cells. (A typed-flavor release ignores the bits; no double drop.)
        // The HINT rides alongside for every rc-shaped element type: it says
        // what the elements are, so an erased READER can decode a raw one
        // (symfony's Table rows are a concrete `vec[string]` read as cells).
        if ($cellVals && $count > 0) { $out .= $this->emitReprStamp($arr, \Compile\MemoryAbi::ARRAY_REPR_CELL); }
        $litHint = $this->elementHintCodeForType($al->type->element);
        $this->unstampedElemCensus($al->type->element, $litHint);
        if ($litHint !== null && $count > 0) { $out .= $this->emitElemHintStamp($arr, $litHint); }
        if (!$cellVals && $this->closureLiteral($al)) { $out .= $this->emitReprStamp($arr, \Compile\MemoryAbi::ARRAY_REPR_CLO); }
        $this->lastValue = $arr;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** From this many elements a constant literal is a data table, not code. */
    private const LIT_TABLE_MIN = 16;

    /**
     * A known-shape literal whose every key and value is an int or string
     * CONSTANT, as one `private constant` laid out exactly like the buffer's
     * entries — the symbol, or '' when some element is not a constant word.
     *
     * Emitted element by element, a lookup table is 3 stores and a key retain
     * per entry, straight-line: polyfill-mbstring and symfony/string put 16k of
     * them into php-cs-fixer's `main` (8.6 MB of IR, 17.5 s of `clang -O2` on
     * that one function, and the function the whole-module optimizer never
     * finished). A table is a `memcpy`. The words need no counts: a string
     * literal is immortal (rc -1), so the retain the element path pays on each
     * key and value is a no-op at run time.
     */
    private function litConstTable(ArrayLit $al, string $shape): string
    {
        $words = $this->litConstWords($al, $shape);
        if ($words === null) { return ''; }
        $init = '[' . (string)\count($words) . ' x i64] [' . \implode(', ', $words) . ']';
        $sym = $this->litTableSym('@.lit.', $init);
        if ($sym[1]) {
            $this->litTableBodies .= $sym[0] . ' = private unnamed_addr constant ' . $init . ", align 8\n";
        }
        return $sym[0];
    }

    /**
     * The symbol of a literal table, named by its content and shared by every
     * literal with the same one; [symbol, true when it has to be defined now].
     * A running number renamed every later table when one literal was added, and
     * each split part naming one of them missed the object cache.
     * @return array{0: string, 1: bool}
     */
    private function litTableSym(string $prefix, string $init): array
    {
        $k = $prefix . $init;
        if (isset($this->litTableSyms[$k])) { return [$this->litTableSyms[$k], false]; }
        $base = $prefix . (string)$this->fnvHash64($init);
        $sym = $base;
        $n = 0;
        while (isset($this->litTableTaken[$sym])) {
            $n = $n + 1;
            $sym = $base . '.' . (string)$n;
        }
        $this->litTableTaken[$sym] = true;
        $this->litTableSyms[$k] = $sym;
        $this->litTableCount = $this->litTableCount + 1;
        return [$sym, true];
    }

    /**
     * The entry words (`i64 …`) of a known-shape literal whose every key and
     * value is an int or string CONSTANT, laid out as the buffer stores them;
     * null when some element is not a constant word.
     * @return string[]|null
     */
    private function litConstWords(ArrayLit $al, string $shape): ?array
    {
        $et = $al->type->element;
        if ($et === null || ($et->kind !== Type::KIND_INT && $et->kind !== Type::KIND_STRING)) { return null; }
        $ew = \intdiv($shape === 'packed' ? \Compile\MemoryAbi::ARRAY_PACKED_ELEMENT_SIZE
                                          : \Compile\MemoryAbi::ARRAY_ENTRY_SIZE, 8);
        $kindW = \intdiv(\Compile\MemoryAbi::ARRAY_ENTRY_KIND_OFFSET, 8);
        $keyW = \intdiv(\Compile\MemoryAbi::ARRAY_ENTRY_KEY_OFFSET, 8);
        $valW = $shape === 'packed' ? 0 : \intdiv(\Compile\MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET, 8);
        $words = [];
        foreach ($al->elements as $el) {
            $v = $el->value;
            $vw = '';
            if ($v instanceof IntConst && $et->kind === Type::KIND_INT && $v->type->kind === Type::KIND_INT) {
                $vw = (string)$v->value;
            } elseif ($v instanceof StringConst && $et->kind === Type::KIND_STRING
                      && $v->type->kind === Type::KIND_STRING) {
                $vw = 'ptrtoint (ptr ' . $this->litStr($v->value) . ' to i64)';
            } else {
                return null;
            }
            /** @var string[] $entry */
            $entry = \array_fill(0, $ew, '0');
            $entry[$valW] = $vw;
            if ($shape === 'hashed') {
                $k = $el->key;
                if (!($k instanceof StringConst)) { return null; }
                $entry[$kindW] = (string)\Compile\MemoryAbi::ARRAY_KIND_STRING;
                $entry[$keyW] = 'ptrtoint (ptr ' . $this->litStr($k->value) . ' to i64)';
            }
            foreach ($entry as $w) { $words[] = 'i64 ' . $w; }
        }
        return $words;
    }

    /**
     * A constant literal as an IMMORTAL array: a writable global laid out as a
     * heap buffer (tag, header, entries) with rc {@see \Compile\MemoryAbi::IMMORTAL_ARRAY_RC},
     * handed out by address — no allocation, no element stores, no free. It is
     * what php does with a literal of constants (an immutable array), and
     * php-cs-fixer builds `[T_COMMENT, T_DOC_COMMENT]` and its kin millions of
     * times: every `$token->isComment()` was a malloc and a free. The rc never
     * reaches 1, so every writer copies first (COW / deimmortal) and every
     * release is a decrement. '' when the literal is not all constants.
     */
    private function immortalLitPtr(ArrayLit $al, string $shape): string
    {
        $words = $this->litConstWords($al, $shape);
        if ($words === null) { return ''; }
        $n = \count($al->elements);
        $flags = $this->elementHintCodeForType($al->type->element) ?? 0;
        if ($shape === 'hashed') { $flags = $flags | \Compile\MemoryAbi::ARRAY_FLAG_HASHED; }
        $hdr = [
            (string)\Compile\MemoryAbi::ARRAY_TAG_MAGIC,
            (string)$n,                                     // len
            (string)$n,                                     // cap
            $shape === 'packed' ? (string)$n : '0',       // next int key
            (string)\Compile\MemoryAbi::IMMORTAL_ARRAY_RC,
            (string)$flags,
            '0',                                            // nbuckets
            '0',                                            // buckets
        ];
        $all = [];
        foreach ($hdr as $h) { $all[] = 'i64 ' . $h; }
        foreach ($words as $w) { $all[] = $w; }
        // Shared by content: the rc never reaches 1, so a writer copies first, and the hash
        // index a lookup builds lazily is the same for the same entries.
        $init = '[' . (string)\count($all) . ' x i64] [' . \implode(', ', $all) . ']';
        $sym = $this->litTableSym('@.ilit.', $init);
        if ($sym[1]) {
            $this->litTableBodies .= $sym[0] . ' = internal global ' . $init . ", align 8\n";
        }
        return 'getelementptr inbounds (i8, ptr ' . $sym[0] . ', i64 8)';
    }

    /**
     * True when a literal element carries a key that is statically a string —
     * the array is then certain to be hashed, so it can be allocated that way.
     * A spread contributes no key of its own (its own keys decide at runtime),
     * and an int / unknown key does not force hashing.
     */
    private function litHasStringKey(ArrayLit $al): bool
    {
        foreach ($al->elements as $el) {
            if ($el->key === null) { continue; }
            if ($el->key->kind === Node::KIND_STRING_CONST
                || $el->key->type->kind === Type::KIND_STRING) {
                return true;
            }
        }
        return false;
    }

    /**
     * Can an array of static type `$t` hold BOXED cells in slots a
     * concrete-element consumer will read raw? True for a declared
     * pointer-element array — the mismatch case — and false for a base that is
     * already cell/erased (its consumers decode anyway) so those pay no call.
     */
    private function elemMayBeCell(Type $t): bool
    {
        if (!$t->isArray()) { return false; }
        $el = $t->element;
        if ($el === null) { return false; }
        return $el->kind === Type::KIND_STRING || $el->kind === Type::KIND_OBJ
            || $el->kind === Type::KIND_ARRAY || Type::isClosureLike($el);
    }

    /**
     * True when a CONCRETE-scalar-element container may hold a buffer another
     * writer cellified: one reachable through a `$GLOBALS` view (a global
     * cell) or a by-ref binding. A plain local's buffer is its own; the check
     * costs a flags load per element read, so it is not paid where no other
     * writer can reach the buffer.
     */
    private function elemMayBeCellified(Node $base): bool
    {
        if ($base->kind !== Node::KIND_LOAD_LOCAL) { return true; }
        if (isset($this->locals->globalBacked[$base->name])) { return true; }
        if (isset($this->locals->refLocals[$base->name])) { return true; }
        return false;
    }

    /** True when a container's static element type is a CLAIM the buffer may
     *  not honour — cell or erased — so an element read whose result is a cell
     *  must decode by the buffer's hint, and a boxed store must encode by it. */
    private function elemMayBeRawHinted(Type $t): bool
    {
        if ($t->kind === Type::KIND_CELL) { return true; }
        if (!$t->isArray()) { return false; }
        $el = $t->element;
        if ($el === null) { return true; }
        return $el->kind === Type::KIND_CELL || $el->kind === Type::KIND_UNKNOWN;
    }

    /**
     * `$erased[$k]` where the subject's kind is only known at run time.
     *
     * The subject and the key are emitted EXACTLY ONCE and the branch follows,
     * so neither side's side effects run twice. Three arms, decided by the
     * NaN-box nibble: an OBJECT (8) calls offsetGet on its runtime class_id, a
     * STRING (4) indexes a byte, everything else keeps the array lookup this
     * path had before.
     *
     * ⚠ A RAW (unboxed) word stays on the array arm deliberately. There an
     * array and a string are both bare pointers, and only an ARRAY can be
     * identified POSITIVELY (its magic at ptr-8; a string carries its refcount
     * there, which no probe can tell from a small integer). "Not provably an
     * array" must therefore not be read as "string" — that would send real
     * arrays to __mir_str_char_at.
     *
     * ONE body per module per KEY CHANNEL, CALLED. Nothing in the three arms is
     * site-specific: the class table is reached through the per-module erased
     * interface dispatcher, and the literal key hash rides in as two i64
     * arguments — so a site keeps only its subject, its key and one call.
     * `eidx.*` was 101.5 MB of a 1.46 GB symfony-demo T5 module.
     */
    private function emitErasedIndexGet(Node $self, ArrayAccess_ $aa): string
    {
        $out = $this->emitNode($aa->array);
        $out .= $this->coerceToI64();
        $cv = $this->lastValue;

        $keyBoxed = $this->keyNeedsBoxing($aa->index);
        $keyIsCell = $this->keyRidesCellChannel($aa->index) || $keyBoxed;
        $keyIsString = $aa->index->type->kind === Type::KIND_STRING
            || $aa->index->kind === Node::KIND_STRING_CONST;
        $out .= $this->emitNode($aa->index);
        if ($keyBoxed) { $out .= $this->boxToCell($aa->index->type); }
        $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
        $key = $this->lastValue;

        // All-i64 arguments: a string key crosses as its address, and the
        // compile-time FNV rides beside it exactly as the direct accessor
        // passes it ({@see EmitLlvm::litKeyHashArgs}).
        $args = 'i64 ' . $cv . ', i64 ';
        if ($keyIsString) {
            $ki = $this->ssa->allocReg();
            $out .= '  ' . $ki . ' = ptrtoint ptr ' . $key . " to i64\n";
            $args .= $ki . $this->litKeyHashArgs($aa->index);
        } else {
            $args .= $key;
        }
        $variant = $keyIsString ? 'str' : ($keyIsCell ? 'cell' : 'int');
        // A CELL result is decoded by the buffer's hint inside the array arm;
        // an UNKNOWN result is not (its consumers deref the word raw), so the
        // two are DIFFERENT bodies — the `c` suffix keeps them apart by name.
        if ($self->type->kind === Type::KIND_CELL) { $variant .= 'c'; }
        // A numeric-string literal was folded to its ARRAY key; an ArrayAccess object at
        // run time must still get the string as written. It rides in as one more argument
        // of the shared body (variant prefix `w_`), so there is still ONE object arm.
        $asWritten = $aa->index instanceof \Compile\Mir\IntConst && $aa->index->fromStr
            && $this->ifaceMethodHolders('ArrayAccess', 'offsetGet') !== [];
        if ($asWritten) {
            $out .= $this->emitNode(\Compile\Mir\IntConst::asWritten($aa->index));
            $out .= $this->coerceToPtr();
            $out .= $this->boxToCell(Type::string_());
            $args .= ', i64 ' . $this->lastValue;
            $variant = 'w_' . $variant;
        }
        // A read the source wrote raises on a missing key / string offset (prefix `x_`).
        if ($aa->missThrows && !$aa->probe) { $variant = 'x_' . $variant; }
        $this->eidxNeeded[$variant] = true;
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @' . $this->mirHelperSym('__mir_eidx_' . $variant)
              . '(' . $args . ")\n";
        // CELLGUARD: the `c` body decodes its array arm by the buffer hint and
        // boxes its string/object arms — a cell read, `opaque`.
        if ($self->type->kind === Type::KIND_CELL) { $this->markCellOpaque($r); }
        $this->eidxLastResult = $r;
        $this->eidxLastSubject = $cv;
        $this->eidxLastObjArm = $this->ifaceMethodHolders('ArrayAccess', 'offsetGet') !== [];
        $this->eidxLastStrArm = !$keyIsString;

        // The callee is done with the key, so a fresh temp dies once
        // ({@see EmitLlvm::keyTempRelease}). The BOXED copy the object arm
        // makes is the same pointer re-tagged, never a second buffer.
        if ($keyIsCell || $keyIsString) {
            $out .= $this->keyTempRelease($aa->index, $key, $keyIsCell);
        }
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        if ($self->type->kind === Type::KIND_FLOAT) {
            $rf = $this->ssa->allocReg();
            $out .= '  ' . $rf . ' = bitcast i64 ' . $r . " to double\n";
            $this->lastValue = $rf;
            $this->lastValueType = 'double';
        }
        return $out;
    }

    /**
     * The shared bodies {@see emitErasedIndexGet} calls — one per key channel
     * the module actually used. `noinline` WITHOUT `optnone`: an erased index
     * is not cold, so the single body is worth optimizing even though the call
     * must not be inlined back into its callers.
     *
     * Named through {@see EmitLlvm::mirHelperSym}: whether there IS an object
     * arm is module-local knowledge, and a `linkonce_odr` body coalesces BY
     * NAME, so a plain name would let one module's body win over another's.
     */
    private function emitErasedIndexFns(): string
    {
        $out = '';
        foreach ($this->eidxNeeded as $variant => $ignoredFlag) {
            $this->ssa->reset();
            $strict = \str_starts_with($variant, 'x_');
            $vbase = $strict ? \substr($variant, 2) : $variant;
            $wKey = \str_starts_with($vbase, 'w_');
            $vbase = $wKey ? \substr($vbase, 2) : $vbase;
            $decode = \str_ends_with($vbase, 'c');
            $keyKind = $decode ? \substr($vbase, 0, -1) : $vbase;
            $keyIsString = $keyKind === 'str';
            $keyIsCell = $keyKind === 'cell';
            $params = 'i64 %eix.a, i64 %eix.k';
            $hashArgs = ', i64 0, i64 0';
            if ($keyIsString) {
                $params .= ', i64 %eix.h, i64 %eix.hh';
                $hashArgs = ', i64 %eix.h, i64 %eix.hh';
            }
            if ($wKey) { $params .= ', i64 %eix.o'; }
            $body = '';
            $key = '%eix.k';
            if ($keyIsString) {
                $kp = $this->ssa->allocReg();
                $body .= '  ' . $kp . " = inttoptr i64 %eix.k to ptr\n";
                $key = $kp;
            }
            $body .= $this->erasedIndexCoreIr('%eix.a', $key, $keyIsCell, $keyIsString, $hashArgs, $decode, $wKey ? '%eix.o' : '', $strict);
            $out .= 'define linkonce_odr i64 @' . $this->mirHelperSym('__mir_eidx_' . $variant)
                  . '(' . $params . ") noinline {\nentry:\n" . $body
                  . '  ret i64 ' . $this->lastValue . "\n}\n\n";
        }
        return $out;
    }

    /**
     * The three-armed body itself, over registers rather than AST: the subject
     * word, the key in its channel, and the trailing hash pair the string-key
     * accessor takes. Sets {@see EmitLlvm::$lastValue} to the result i64.
     */
    private function erasedIndexCoreIr(
        string $cv,
        string $key,
        bool $keyIsCell,
        bool $keyIsString,
        string $hashArgs,
        bool $decode = false,
        string $objKeyCell = '',
        bool $strict = false,
    ): string {
        $holders = $this->ifaceMethodHolders('ArrayAccess', 'offsetGet');
        $out = '';
        // offsetGet takes `mixed $offset`, so the object arm needs the key BOXED.
        // Boxing is pure — doing it up front keeps both arms off a second emit.
        // Only worth emitting when there IS an object arm.
        $keyCell = $objKeyCell !== '' ? $objKeyCell : $key;
        if ($objKeyCell === '' && !$keyIsCell && $holders !== []) {
            $this->lastValue = $key;
            $this->lastValueType = $keyIsString ? 'ptr' : 'i64';
            $out .= $this->boxToCell($keyIsString ? Type::string_() : Type::int_());
            $keyCell = $this->lastValue;
        }

        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $isBox = $this->ssa->allocReg();
        $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $cv . ", -4503599627370496\n";
        $ts = $this->ssa->allocReg();
        $out .= '  ' . $ts . ' = lshr i64 ' . $cv . ", 48\n";
        $nib = $this->ssa->allocReg();
        $out .= '  ' . $nib . ' = and i64 ' . $ts . ", 15\n";
        $arrL = $this->ssa->allocLabel('eidx.arr');
        $endL = $this->ssa->allocLabel('eidx.end');

        if ($holders !== []) {
            $objL = $this->ssa->allocLabel('eidx.obj');
            $notObjL = $this->ssa->allocLabel('eidx.notobj');
            $isObjNib = $this->ssa->allocReg();
            $out .= '  ' . $isObjNib . ' = icmp eq i64 ' . $nib . ", 8\n";
            $isObj = $this->ssa->allocReg();
            $out .= '  ' . $isObj . ' = and i1 ' . $isBox . ', ' . $isObjNib . "\n";
            $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $notObjL . "\n";

            $out .= $objL . ":\n";
            $pm = $this->ssa->allocReg();
            $out .= '  ' . $pm . ' = and i64 ' . $cv . ", 281474976710655\n";
            $pp = $this->ssa->allocReg();
            $out .= '  ' . $pp . ' = inttoptr i64 ' . $pm . " to ptr\n";
            $out .= $this->emitErasedIfaceCall($pp, 'ArrayAccess', 'offsetGet', [$keyCell]);
            // ArrayAccess::offsetGet returns mixed: an erased implementation may hand back a raw object/array.
            // Probe and box containers before the result enters the cell channel.
            $out .= $this->boxUnknownShallowIr();
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $endL . "\n";

            $out .= $notObjL . ":\n";
        }

        // A STRING subject indexes a byte. A string KEY is excluded: php has no
        // string offset by string key (`$s['id']` is a TypeError), so the array
        // path already answers that shape.
        if (!$keyIsString) {
            $strL = $this->ssa->allocLabel('eidx.str');
            $isStrNib = $this->ssa->allocReg();
            $out .= '  ' . $isStrNib . ' = icmp eq i64 ' . $nib . ", 4\n";
            $isStr = $this->ssa->allocReg();
            $out .= '  ' . $isStr . ' = and i1 ' . $isBox . ', ' . $isStrNib . "\n";
            $out .= '  br i1 ' . $isStr . ', label %' . $strL . ', label %' . $arrL . "\n";

            $out .= $strL . ":\n";
            $sm = $this->ssa->allocReg();
            $out .= '  ' . $sm . ' = and i64 ' . $cv . ", 281474976710655\n";
            $sp = $this->ssa->allocReg();
            $out .= '  ' . $sp . ' = inttoptr i64 ' . $sm . " to ptr\n";
            // The OFFSET rides the same erased channel as the subject, so unbox
            // it to a machine int before it can index bytes — this is the half
            // the old int-only guard silently skipped.
            $si = $key;
            if ($keyIsCell) {
                $this->lastValue = $key;
                $this->lastValueType = 'i64';
                $out .= $this->unboxCellToType(Type::int_());
                $si = $this->lastValue;
            }
            if ($strict) { $out .= $this->strOffsetRangeCheck($sp, $si); }
            $ch = $this->ssa->allocReg();
            $out .= '  ' . $ch . ' = call ptr @__mir_str_char_at(ptr ' . $sp
                  . ', i64 ' . $si . ")\n";
            $this->lastValue = $ch;
            $this->lastValueType = 'ptr';
            // Re-box: the array arm yields a cell, so every arm must agree.
            $out .= $this->boxToCell(Type::string_());
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $endL . "\n";
        } else {
            $out .= '  br label %' . $arrL . "\n";
        }

        $out .= $arrL . ":\n";
        $am = $this->ssa->allocReg();
        $out .= '  ' . $am . ' = and i64 ' . $cv . ", 281474976710655\n";
        $ap = $this->ssa->allocReg();
        $out .= '  ' . $ap . ' = inttoptr i64 ' . $am . " to ptr\n";
        $av = $this->ssa->allocReg();
        $quietMiss = '';
        if ($strict) {
            // Only an ARRAY subject raises the missing key: a boxed null / scalar
            // is php's other warning, and reads 0 as before. A raw word is the
            // array pointer itself.
            $isArrNib = $this->ssa->allocReg();
            $out .= '  ' . $isArrNib . ' = icmp eq i64 ' . $nib . ", 7\n";
            $notBox = $this->ssa->allocReg();
            $out .= '  ' . $notBox . ' = xor i1 ' . $isBox . ", true\n";
            $isArr = $this->ssa->allocReg();
            $out .= '  ' . $isArr . ' = or i1 ' . $notBox . ', ' . $isArrNib . "\n";
            $ap2 = $this->ssa->allocReg();
            $out .= '  ' . $ap2 . ' = select i1 ' . $isArr . ', ptr ' . $ap . ", ptr null\n";
            $out .= $this->emitMissThrowingRead($ap2, $key, $keyIsCell, $keyIsString, $hashArgs);
            $out .= '  ' . $av . ' = add i64 ' . $this->lastValue . ", 0\n";
        } elseif ($decode) {
            // a quiet CELL read (a write fetch, unset's level guard, `@`): a missing key is php's null, not the 0 word (#843)
            if ($keyIsCell) {
                $this->rt->needsCellKey = true;
                $out .= '  ' . $av . ' = call ptr @__mir_array_lookup_cell(ptr ' . $ap . ', i64 ' . $key . ")\n";
            } elseif ($keyIsString) {
                $out .= '  ' . $av . ' = call ptr @__mir_array_lookup_str(ptr ' . $ap . ', ptr ' . $key . $hashArgs . ")\n";
            } else {
                $out .= '  ' . $av . ' = call ptr @__mir_array_lookup_int(ptr ' . $ap . ', i64 ' . $key . ")\n";
            }
            $quietMiss = $this->ssa->allocReg();
            $out .= '  ' . $quietMiss . ' = icmp eq ptr ' . $av . ', @' . \Compile\MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL . "\n";
            $w = $this->ssa->allocReg();
            $out .= '  ' . $w . ' = load i64, ptr ' . $av . "\n";
            $av = $w;
        } elseif ($keyIsCell) {
            $this->rt->needsCellKey = true;
            $out .= '  ' . $av . ' = call i64 @__mir_array_get_cell(ptr ' . $ap
                  . ', i64 ' . $key . ")\n";
        } elseif ($keyIsString) {
            $out .= '  ' . $av . ' = call i64 @__mir_array_get_str(ptr ' . $ap
                  . ', ptr ' . $key . $hashArgs . ")\n";
        } else {
            $out .= '  ' . $av . ' = call i64 @__mir_array_get_int(ptr ' . $ap
                  . ', i64 ' . $key . ")\n";
        }
        // The element may hold a REFERENCE (`[&$a[$k]]` promoted it), and an
        // erased read answers what it refers to. Unconditional, through the
        // array runtime's own owner rather than the needsTagged-gated helper —
        // this body is emitted wherever the array runtime is, and a cell base
        // is exactly the base a reference-holding array arrives through.
        // A cell base is the channel most likely to carry a raw-hinted buffer
        // (an array that crossed a `mixed` slot); a CELL result is decoded by
        // the buffer's hint first — the same rule as the concrete-base read.
        // An UNKNOWN result is left raw (`$decode` false). A REF is
        // CELL-hinted, so it survives the decode.
        $avx = $av;
        if ($decode) {
            $avx = $this->ssa->allocReg();
            $out .= '  ' . $avx . ' = call i64 @__mir_elem_decode(ptr ' . $ap . ', i64 ' . $av . ")\n";
        }
        $avd = $this->ssa->allocReg();
        $out .= '  ' . $avd . ' = call i64 @__mir_deref_cell(i64 ' . $avx . ")\n";
        if ($quietMiss !== '') {
            $sel = $this->ssa->allocReg();
            $out .= '  ' . $sel . ' = select i1 ' . $quietMiss . ', i64 ' . (string)\Compile\MemoryAbi::CELL_NULL . ', i64 ' . $avd . "\n";
            $avd = $sel;
        }
        $out .= '  store i64 ' . $avd . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";

        $out .= $endL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `$s[$i]` read past either end of a non-null string raises php's warning
     * text, `Uninitialized string offset N` (#718); `@$s[$i]` keeps the "".
     */
    private function strOffsetRangeCheck(string $s, string $idx): string
    {
        $in = $this->ssa->allocReg();
        $out = '  ' . $in . ' = call i1 @__mir_str_offset_isset(ptr ' . $s . ', i64 ' . $idx . ")\n";
        $nn = $this->ssa->allocReg();
        $out .= '  ' . $nn . ' = icmp ne ptr ' . $s . ", null\n";
        $oob = $this->ssa->allocReg();
        $out .= '  ' . $oob . ' = xor i1 ' . $in . ", true\n";
        $raise = $this->ssa->allocReg();
        $out .= '  ' . $raise . ' = and i1 ' . $oob . ', ' . $nn . "\n";
        $thrL = $this->ssa->allocLabel('stroff.oob');
        $okL = $this->ssa->allocLabel('stroff.ok');
        $out .= '  br i1 ' . $raise . ', label %' . $thrL . ', label %' . $okL . "\n";
        $out .= $thrL . ":\n";
        $out .= '  call i64 @manticore___mir_uninit_str_offset(i64 ' . $idx . ")\n";
        $out .= '  br label %' . $okL . "\n";
        $out .= $okL . ":\n";
        return $out;
    }

    /**
     * A {@see ArrayAccess_::$missThrows} element read: one lookup, and its miss
     * raises php's warning text through the prelude (`__mir_undefined_key_*`).
     * The hit word is the slot content, as `__mir_array_get_*` answers; a null
     * base (a `?array` holding null) reads 0 as before. `$key` stays live until
     * the raise, so the caller releases a fresh key after this.
     */
    private function emitMissThrowingRead(string $arr, string $key, bool $keyIsCell, bool $keyIsString, string $hashArgs): string
    {
        $p = $this->ssa->allocReg();
        if ($keyIsCell) {
            $this->rt->needsCellKey = true;
            $out = '  ' . $p . ' = call ptr @__mir_array_lookup_cell(ptr ' . $arr . ', i64 ' . $key . ")\n";
        } elseif ($keyIsString) {
            $out = '  ' . $p . ' = call ptr @__mir_array_lookup_str(ptr ' . $arr . ', ptr ' . $key . $hashArgs . ")\n";
        } else {
            $out = '  ' . $p . ' = call ptr @__mir_array_lookup_int(ptr ' . $arr . ', i64 ' . $key . ")\n";
        }
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = load i64, ptr ' . $p . "\n";
        $miss = $this->ssa->allocReg();
        $out .= '  ' . $miss . ' = icmp eq ptr ' . $p . ', @' . \Compile\MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL . "\n";
        $nn = $this->ssa->allocReg();
        $out .= '  ' . $nn . ' = icmp ne ptr ' . $arr . ", null\n";
        $raise = $this->ssa->allocReg();
        $out .= '  ' . $raise . ' = and i1 ' . $miss . ', ' . $nn . "\n";
        $thrL = $this->ssa->allocLabel('key.miss');
        $okL = $this->ssa->allocLabel('key.ok');
        $out .= '  br i1 ' . $raise . ', label %' . $thrL . ', label %' . $okL . "\n";
        $out .= $thrL . ":\n";
        if ($keyIsCell) {
            $out .= '  call i64 @manticore___mir_undefined_key_cell(i64 ' . $key . ")\n";
        } elseif ($keyIsString) {
            $ki = $this->ssa->allocReg();
            $out .= '  ' . $ki . ' = ptrtoint ptr ' . $key . " to i64\n";
            $out .= '  call i64 @manticore___mir_undefined_key_str(i64 ' . $ki . ")\n";
        } else {
            $out .= '  call i64 @manticore___mir_undefined_key_int(i64 ' . $key . ")\n";
        }
        $out .= '  br label %' . $okL . "\n";
        $out .= $okL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = select i1 ' . $miss . ', i64 0, i64 ' . $w . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitArrayAccessUnified(Node $self, ArrayAccess_ $aa): string
    {
        $bad = $this->illegalOffsetThrow($aa->array, $aa->index);
        if ($bad !== null) { return $bad; }
        // `$a[$k] ?? d` probed the key already ({@see emitCoalesceArrayLookup}):
        // base, key and the found word arrive evaluated, and only the decode below
        // runs. Consumed here so nothing nested can see it.
        $pre = $this->coalescePre;
        $this->coalescePre = null;
        if ($pre !== null && $pre['node'] !== $aa) { $pre = null; }
        $out = '';
        if ($pre === null) {
            $out = $this->emitNode($aa->array);
            // A `mixed`/cell base (e.g. a nested value out of json_decode) — and an
            // ERASED one, which may hold the very same boxed word — carries the
            // array pointer NaN-boxed ({@see arrayBaseToPtr}).
            $out .= $this->arrayBaseToPtr($aa->array->type);
            $arrPtr = $this->lastValue;
        } else {
            $arrPtr = $pre['arr'];
        }
        // A `mixed`/cell index (int-OR-string at runtime) → dispatch helper.
        $keyIsCell = $this->keyRidesCellChannel($aa->index);
        $keyIsString = $aa->index->type->kind === Type::KIND_STRING
            || $aa->index->kind === Node::KIND_STRING_CONST;
        if ($pre === null) {
            $out .= $this->emitNode($aa->index);
            $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
            $key = $this->lastValue;
        } else {
            $key = $pre['key'];
        }
        $reg = $pre !== null ? $pre['word'] : $this->ssa->allocReg();
        $quietMiss = '';
        if ($pre !== null) {
            // the word came from the probe
        } elseif ($aa->missThrows && !$aa->probe) {
            $out .= $this->emitMissThrowingRead($arrPtr, $key, $keyIsCell, $keyIsString, $keyIsString ? $this->litKeyHashArgs($aa->index) : '');
            $reg = $this->lastValue;
        } elseif ($self->type->kind === Type::KIND_CELL) {
            // a quiet CELL read (a write fetch, unset's level guard, `@`): a missing key is php's null, not the 0 word (#843)
            $p = $this->ssa->allocReg();
            if ($keyIsCell) {
                $this->rt->needsCellKey = true;
                $out .= '  ' . $p . ' = call ptr @__mir_array_lookup_cell(ptr ' . $arrPtr . ', i64 ' . $key . ")\n";
            } elseif ($keyIsString) {
                $out .= '  ' . $p . ' = call ptr @__mir_array_lookup_str(ptr ' . $arrPtr . ', ptr ' . $key . $this->litKeyHashArgs($aa->index) . ")\n";
            } else {
                $out .= '  ' . $p . ' = call ptr @__mir_array_lookup_int(ptr ' . $arrPtr . ', i64 ' . $key . ")\n";
            }
            $out .= '  ' . $reg . ' = load i64, ptr ' . $p . "\n";
            $quietMiss = $this->ssa->allocReg();
            $out .= '  ' . $quietMiss . ' = icmp eq ptr ' . $p . ', @' . \Compile\MemoryAbi::ARRAY_LOOKUP_MISS_SYMBOL . "\n";
        } elseif ($keyIsCell) {
            $this->rt->needsCellKey = true;
            $out .= '  ' . $reg . ' = call i64 @__mir_array_get_cell(ptr ' . $arrPtr . ', i64 ' . $key . ")\n";
        } elseif ($keyIsString) {
            $out .= '  ' . $reg . ' = call i64 @__mir_array_get_str(ptr ' . $arrPtr . ', ptr ' . $key . $this->litKeyHashArgs($aa->index) . ")\n";
        } else {
            $out .= '  ' . $reg . ' = call i64 @__mir_array_get_int(ptr ' . $arrPtr . ', i64 ' . $key . ")\n";
        }
        // A read keeps no key — drop a fresh one ({@see EmitLlvm::keyTempRelease}).
        if ($keyIsCell || $keyIsString) {
            $out .= $this->keyTempRelease($aa->index, $key, $keyIsCell);
        }
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        // A CELL result read out of a buffer that may be raw-hinted is decoded
        // by the buffer's own hint: the static type promised the consumer a
        // cell, and the hint — not the type — says what the word is (a
        // `vec[string]` literal assigned to an `array<string,mixed>` property
        // reads back a bare pointer otherwise). Paired with `__mir_elem_encode`
        // on the store side, {@see emitStoreElemValue}; docs/design/value-channels.md.
        if ($self->type->kind === Type::KIND_CELL && $this->elemMayBeRawHinted($aa->array->type)) {
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = call i64 @__mir_elem_decode(ptr ' . $arrPtr . ', i64 ' . $reg . ")\n";
            $reg = $d;
            $this->lastValue = $reg;
            // CELLGUARD: decoded by the buffer's hint — an element read from a
            // cell channel, `opaque` like every other slot read typed cell.
            $this->markCellOpaque($reg);
        }
        // A REFERENCE element yields what it refers to. This is not the decode
        // the ⚠ note below refuses: that one would hand a consumer a CELL where
        // it was promised a raw word, inventing a representation. A ref deref
        // only ever REMOVES one — `$refs[0]` in php IS the referenced value, and
        // there is no rvalue spelling for the binding itself.
        if ($this->rt->needsRefCells && $this->elemSlotMayHoldRef($aa->array->type)) {
            $this->rt->needsTagged = true;
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = call i64 @__manticore_deref(i64 ' . $reg . ")\n";
            $this->propagateCellProvenance($reg, $d);
            $reg = $d;
            $this->lastValue = $reg;
        }
        if ($quietMiss !== '') {
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = select i1 ' . $quietMiss . ', i64 ' . (string)\Compile\MemoryAbi::CELL_NULL . ', i64 ' . $reg . "\n";
            $this->propagateCellProvenance($reg, $d);
            $reg = $d;
            $this->lastValue = $reg;
        }
        // ⚠ An UNKNOWN result is NOT decoded into a CELL by the array's hint:
        // its consumers deref it raw (`function sset(array $x) { $x["k"] = "z";
        // return $x["k"]; }` returns the word into a string slot), so a decode
        // would invent a representation the static type never promised. The
        // CELL result is decoded above, now that the store side re-encodes.
        //
        // A SHAPE read (InferNodes typed it with the FIELD, shapeCheck != 0)
        // decodes the word by the claimed kind in one call: the buffer is a
        // cell buffer whenever the fields differ, and `__mir_elem_untag_kind`
        // already asks the hint at run time and hands back the raw word
        // unchanged for a raw-hinted buffer. `__mir_cell_to_kind` handles the
        // pointer kinds (string / object / ARRAY) and the scalars alike — the
        // two kind-specific branches below never covered an array-typed field,
        // which is how `emitSpreadFill`'s `array{0:string,1:string[]}` handed
        // `vdArmSpread` a NaN-boxed word as its `$regs` array.
        $shapeDecoded = false;
        if ($aa->shapeCheck !== 0) {
            $kc = $this->elementHintCodeForType($self->type);
            // A closure / enum / struct / Ffi\Ptr / Generator field has NO
            // hint code (the exclusion above is about the DROP flavor, not
            // whether the word is a pointer) — `$f = $p[0]; $f(1)` left `$f`
            // the raw NaN-boxed word. `__mir_cell_to_kind`'s `ptrk` arm only
            // strips the tag (NULL → 0), which is right for any pointer kind.
            if ($kc === null && (Type::isClosureLike($self->type) || $self->type->kind === Type::KIND_OBJ)) {
                $kc = \Compile\MemoryAbi::ARRAY_ELEM_HINT_OBJ;
            }
            if ($kc !== null && $kc !== \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) {
                // A SHAPE read: the static type is a docblock claim, so before
                // the untag below trusts it, ask the buffer. `__mir_elem_kind_is`
                // answers 1 for a raw-hinted buffer (nothing to check) and for
                // a cell whose nibble matches the claim; 0 throws TypeError
                // through the prelude. Checked on the still-boxed word. A
                // cell-typed field never sets shapeCheck ({@see InferNodes}).
                $ok = $this->ssa->allocReg();
                $out .= '  ' . $ok . ' = call i64 @__mir_elem_kind_is(ptr ' . $arrPtr . ', i64 ' . $reg
                      . ', i64 ' . (string)$kc . ', i64 ' . ($aa->shapeCheck === 2 ? '1' : '0') . ")\n";
                $okb = $this->ssa->allocReg();
                $out .= '  ' . $okb . ' = icmp ne i64 ' . $ok . ", 0\n";
                $badL = $this->ssa->allocLabel('shape.bad');
                $contL = $this->ssa->allocLabel('shape.ok');
                $out .= '  br i1 ' . $okb . ', label %' . $contL . ', label %' . $badL . "\n";
                $out .= $badL . ":\n";
                $keyStr = $aa->index->kind === Node::KIND_STRING_CONST
                    ? $aa->index->value : (string)$aa->index->value;
                $where = $aa->array->type->phpString() . ' key ' . $keyStr;
                $expected = $self->type->phpString();
                // The thrower names what it was GIVEN through `get_debug_type`,
                // which reads a cell: a raw-hinted buffer's word is boxed by
                // that hint first (`__mir_elem_decode`), so an int buffer under
                // a string field says `int given`, not the tag bits of a
                // pointer read as a cell. A CELL buffer's word passes through.
                $given = $this->ssa->allocReg();
                $out .= '  ' . $given . ' = call i64 @__mir_elem_decode(ptr ' . $arrPtr
                      . ', i64 ' . $reg . ")\n";
                // A prelude fn takes every argument as an i64 word and returns
                // one, even a `void` ({@see EmitLlvmBuiltins::biGettype}).
                $out .= '  call i64 @manticore___mir_shape_type_error(i64 ' . $given
                      . ', i64 ptrtoint (ptr ' . $this->strRef($where) . ' to i64)'
                      . ', i64 ptrtoint (ptr ' . $this->strRef($expected) . " to i64))\n";
                // The prelude fn throws and never returns; the edge
                // only satisfies the verifier.
                $out .= '  br label %' . $contL . "\n";
                $out .= $contL . ":\n";
                $u = $this->ssa->allocReg();
                // An ENUM field is KIND_OBJ, so it took the pointer untag and
                // the consumer got the per-case SINGLETON ADDRESS where it
                // expects an ORDINAL. `__mir_elem_enum_ordinal` is that one
                // kind's decode; every other object field is a real pointer.
                if ($this->isEnumType($self->type)) {
                    $out .= '  ' . $u . ' = call i64 @__mir_elem_enum_ordinal(ptr ' . $arrPtr
                          . ', i64 ' . $reg . ")\n";
                } else {
                    $out .= '  ' . $u . ' = call i64 @__mir_elem_untag_kind(ptr ' . $arrPtr
                          . ', i64 ' . $reg . ', i64 ' . (string)$kc . ")\n";
                }
                $reg = $u;
                $this->lastValue = $reg;
                $shapeDecoded = true;
            }
        }
        // The OTHER direction is sound and is done: a result the static type
        // already calls a STRING or an OBJECT must be a raw pointer, so if the
        // array says its slots are boxed cells, strip the tag. Nothing
        // downstream is told anything new — it was promised a pointer and now
        // gets one. Two witnesses: symfony's `$this->headers[0]` (a declared
        // `string[]` fed from cell rows) printed the tag bits, and a BY-REF
        // array param written back from an erased local (`$read = $nr;` in
        // stream_select) handed the caller boxed elements under a `vec[obj]`
        // static type — `$r[0] instanceof R` then inttoptr'd the tag.
        $rk = $self->type->kind;
        if (!$shapeDecoded
            && ($rk === Type::KIND_STRING || $rk === Type::KIND_OBJ || $rk === Type::KIND_ARRAY
                || Type::isClosureLike($self->type))
            && $this->elemMayBeCell($aa->array->type)) {
            $this->rt->needsElemUntag = true;
            $u = $this->ssa->allocReg();
            $out .= '  ' . $u . ' = call i64 @__mir_elem_untag(ptr ' . $arrPtr
                  . ', i64 ' . $reg . ")\n";
            $reg = $u;
            $this->lastValue = $reg;
        }
        // The scalar half of the same rule: a `vec[int]` (float, bool) claim over
        // a buffer some cell-typed writer cellified — `$GLOBALS['list'][] = 5`
        // on the buffer `global $list` still reads raw — is unboxed by kind
        // when, and only when, the buffer says CELL.
        if (!$shapeDecoded && ($rk === Type::KIND_INT || $rk === Type::KIND_FLOAT || $rk === Type::KIND_BOOL)
            && $this->elemMayBeCellified($aa->array)) {
            $u = $this->ssa->allocReg();
            $out .= '  ' . $u . ' = call i64 @__mir_elem_untag_kind(ptr ' . $arrPtr
                  . ', i64 ' . $reg . ', i64 ' . (string)$this->elementHintCodeForType($self->type) . ")\n";
            $reg = $u;
            $this->lastValue = $reg;
        }
        // …and a read keeps no BASE either: `mkarr($i)[0]` built an array for
        // one element. {@see EmitLlvm::baseTempRelease}. AFTER every decode above
        // — a shape or cellified read asks the buffer's own hint, so releasing
        // first read the header of a freed buffer (`Async\stats()['x']`).
        $out .= $this->baseTempRelease($aa->array, $arrPtr, true, $self->type);
        if ($self->type->kind === Type::KIND_FLOAT) {
            $regF = $this->ssa->allocReg();
            $out .= '  ' . $regF . ' = bitcast i64 ' . $reg . " to double\n";
            $this->lastValue = $regF;
            $this->lastValueType = 'double';
        }
        // CELLGUARD: the element SLOT's own declared type says `cell` — the
        // exact trust {@see EmitLlvmLocals::emitLoadLocal} / emitPropertyAccess
        // / emitStaticProp already give a slot typed cell. The condition reads
        // the ARRAY's element type (`$aa->array->type->element`), never
        // `$self->type` and never `$aa->array->type` itself: this function is
        // only reached for a CONCRETE base (an erased/cell base routes through
        // {@see emitErasedIndexGet} instead, which must stay unmarked — that
        // path is one of this epic's named suspect channels, and its own
        // `$self->type` reads `Type::KIND_CELL` for a reason unrelated to any
        // element type, so it cannot be reused here). Marks the register that
        // is actually returned; inserts no IR.
        $elemT = $aa->array->type->element;
        if ($elemT !== null && $elemT->kind === Type::KIND_CELL) {
            $this->markCellOpaque($this->lastValue);
        }
        return $out;
    }

    /**
     * The `__mir_array_cow*` variant for a container of static type `$t` — the
     * exact counterpart of {@see EmitLlvm::discardReleaseFlavor}'s choice, so
     * a cow retains what the release will drop. An erased / cell base carries
     * NaN-boxed elements → the cell variant.
     */
    /**
     * The element-repr code to stamp when an rc-managed value lands in an
     * ERASED (vec[unknown]) array — else null (scalar / erased / no-rc value, or
     * a concrete-element array that already carries a typed release flavor). The
     * value already gives the array a droppable +1 (a fresh producer transfers,
     * a borrow is retained — see {@see EmitLlvmMemory::rcRetainByType}); the
     * stamp lets the plain repr release drop it. Homogeneity is guaranteed
     * upstream: a heterogeneous erased array is promoted to vec[cell] (the
     * array-repr-conflict check), so it never reaches this raw path.
     *
     * ⚠ OWNERSHIP, not shape — a concrete-element array must NOT be stamped
     * here even though its elements are perfectly describable: `uasort` moves
     * them into a fresh buffer and writes it back WITHOUT retaining, so a
     * stamped source frees the strings the result still points at
     * (`natsort` over a `vec[string]`). Shape is the separate hint nibble,
     * {@see elementHintCodeForType}.
     */
    private function erasedReprCode(StoreElement $se): ?int
    {
        $at = $this->storeBaseReleaseType($se);
        // Only the erased path (element unknown) releases via the repr helper;
        // a concrete element uses vecstr/vecobj/veccell and must not be stamped.
        $erased = $at->kind === Type::KIND_UNKNOWN
            || ($at->element !== null && $at->element->kind === Type::KIND_UNKNOWN)
            || ($at->element === null && ($at->isVec() || $at->isAssoc()));
        if (!$erased) { return null; }
        $vt = $se->value->type;
        $vk = $vt->kind;
        if ($vk === Type::KIND_STRING) { return \Compile\MemoryAbi::ARRAY_REPR_STR; }
        if ($vk === Type::KIND_ARRAY) { return \Compile\MemoryAbi::ARRAY_REPR_ARR; }
        // NOT KIND_CELL: a raw CELL value stored into the erased else-branch is
        // NOT co-owned (rcRetainByType returns '' for a cell — a borrowed
        // string|false from readdir), so stamping CELL would drop a string the
        // array never retained (the stat_functions UAF). A cell value stays
        // unstamped (borrowed, its owner frees it); a genuinely-owned cell rides
        // the boxVal path (retainCellPayload) or a cell LITERAL self-stamps.
        if ($vk === Type::KIND_OBJ) {
            $cls = $vt->class ?? '';
            if ($cls === 'Ffi\\Ptr') { return null; }
            if ($cls === 'Generator') { return \Compile\MemoryAbi::ARRAY_REPR_STR; }
            if ($cls !== '' && isset($this->classes[$cls]) && $this->classes[$cls]->isStruct) { return null; }
            if ($this->isClosureClass($cls)) { return null; }
            if ($this->isEnumClass($cls)) { return null; }
            return \Compile\MemoryAbi::ARRAY_REPR_OBJ;
        }
        return null;
    }

    /**
     * The type the RELEASE of this store's base will be chosen from — the type
     * pinned on the rc local at its FIRST owned store ({@see
     * InsertMemoryOps}), not the possibly-narrowed type at this site.
     *
     * The two must be read from ONE place or the array is left half-described.
     * `$out = []; …; if (…) { $out[$k] = ''; continue; } $out[$k2] = substr(…);`
     * is the shape that proved it: the first store still saw `assoc[string,
     * unknown]` and stamped STR, the second saw the NARROWED `assoc[string,
     * string]` and stamped nothing — and since only the second one ever runs,
     * the buffer reached its release with repr bits of zero while the release
     * itself was chosen from the erased type, i.e. the plain repr walk. It
     * dropped nothing: two leaked strings per call, the whole of `parseQuery`.
     *
     * Reading the local's recorded type here also keeps the ⚠ above intact — a
     * local whose recorded type is CONCRETE stays unstamped even where a store
     * site sees it erased, which is exactly the `uasort`/`natsort` write-back
     * the flavored release owns.
     */
    private function storeBaseReleaseType(StoreElement $se): Type
    {
        $base = $se->array;
        if ($base->kind !== Node::KIND_LOAD_LOCAL) { return $base->type; }
        $mo = $this->frame->ownLocals[$base->name] ?? null;
        if ($mo === null) { return $base->type; }
        // A MIXED slot's recorded type is only its RAW half; the load's flow
        // type says which half this store sees.
        if (isset($this->frame->mixedFlagSlots[$base->name])) { return $base->type; }
        $t = $mo->target;
        if ($t === null) { return $base->type; }
        return $t->type;
    }

    /**
     * The element-KIND HINT for an element type — what the elements ARE, said
     * without any claim about ownership ({@see MemoryAbi::ARRAY_ELEM_HINT_MASK}).
     * The exclusions mirror {@see EmitLlvm::discardReleaseFlavor}: a decoded
     * cell is later DROPPED by tag, so anything without the rc header that tag
     * implies — `#[Struct]`, `Ffi\Ptr`, a closure, an enum singleton, a
     * Generator frame (str-style header, object tag) — must stay hintless and
     * ride raw, exactly as it does today. A scalar has a code too: a raw int
     * found through a cell channel is otherwise a tag-0 word.
     */
    /**
     * Census `own.residual.elem-unstamped`: a literal whose element type owns
     * an rc value yet names no hint leaves its buffer undescribed, and every
     * copy of it then adopts by repr bits nobody stamped while its typed owner
     * releases by flavor — the pairing {@see EmitLlvmMemory::arrayValueCopyIr}
     * relies on. Expected 0: the all-object union was the last such producer.
     */
    private function unstampedElemCensus(?Type $el, ?int $hint): void
    {
        if (!\Compile\Stats::$on || $hint !== null || $el === null) { return; }
        $k = $el->kind;
        if ($k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN || $this->isClosureValueType($el)) { return; }
        $f = $this->discardReleaseFlavor($el);
        if ($f === '' || $f === 'buf') { return; }
        \Compile\Stats::bump('own.residual.elem-unstamped', 1);
    }

    private function elementHintCodeForType(?Type $el): ?int
    {
        if ($el === null) { return null; }
        $k = $el->kind;
        if ($k === Type::KIND_STRING) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_STR; }
        if ($k === Type::KIND_ARRAY) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_ARR; }
        if ($k === Type::KIND_CELL) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL; }
        if ($k === Type::KIND_INT) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_INT; }
        if ($k === Type::KIND_FLOAT) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_FLOAT; }
        if ($k === Type::KIND_BOOL) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_BOOL; }
        if ($k === Type::KIND_OBJ) {
            $cls = $el->class;
            if ($cls === null) { $cls = ''; }
            if ($cls === 'Ffi\\Ptr' || $cls === 'Generator') { return null; }
            if ($cls !== '' && isset($this->classes[$cls]) && $this->classes[$cls]->isStruct) { return null; }
            if ($this->isClosureClass($cls)) { return null; }
            if ($this->isEnumClass($cls)) { return null; }
            return \Compile\MemoryAbi::ARRAY_ELEM_HINT_OBJ;
        }
        if ($this->own->objUnionElem($el)) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_OBJ; }
        return null;
    }

    /** The hint that matches an ownership repr code — the two nibbles are
     *  stamped together on the erased path so a reader can decode what the
     *  release will drop. */
    private function hintForReprCode(int $repr): ?int
    {
        if ($repr === \Compile\MemoryAbi::ARRAY_REPR_STR) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_STR; }
        if ($repr === \Compile\MemoryAbi::ARRAY_REPR_OBJ) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_OBJ; }
        if ($repr === \Compile\MemoryAbi::ARRAY_REPR_ARR) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_ARR; }
        if ($repr === \Compile\MemoryAbi::ARRAY_REPR_CELL) { return \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL; }
        return null;
    }

    /** Emit `flags = (flags & ~HINT_MASK) | code` on `$arrPtr` — record what
     *  the elements ARE. Ownership-free: no release/retain/cow reads it. */
    private function emitElemHintStamp(string $arrPtr, int $code): string
    {
        $fo = (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET;
        $fp = $this->ssa->allocReg();
        $out  = '  ' . $fp . ' = getelementptr inbounds i8, ptr ' . $arrPtr . ', i64 ' . $fo . "\n";
        $fl = $this->ssa->allocReg();
        $out .= '  ' . $fl . ' = load i64, ptr ' . $fp . "\n";
        $cl = $this->ssa->allocReg();
        $out .= '  ' . $cl . ' = and i64 ' . $fl . ', '
              . (string)(~\Compile\MemoryAbi::ARRAY_ELEM_HINT_MASK) . "\n";
        $nw = $this->ssa->allocReg();
        $out .= '  ' . $nw . ' = or i64 ' . $cl . ', ' . (string)$code . "\n";
        $out .= '  store i64 ' . $nw . ', ptr ' . $fp . "\n";
        return $out;
    }

    /**
     * The store half of the element-channel rule: `__mir_elem_encode` makes
     * `$arrPtr`'s buffer a CELL buffer before {@see $elemValReg} (a boxed
     * cell) lands in it — a raw-hinted buffer is cellified in place, an
     * unstamped one is stamped. The mirror of the read decode in
     * {@see emitArrayAccessUnified}.
     */
    private function emitElemEncode(string $arrPtr): string
    {
        $enc = $this->ssa->allocReg();
        $out = '  ' . $enc . ' = call i64 @__mir_elem_encode(ptr ' . $arrPtr . ', i64 ' . $this->elemValReg . ")\n";
        // The cell goes in as it came: a pass-through for the guard.
        $this->propagateCellProvenance($this->elemValReg, $enc);
        $this->elemValReg = $enc;
        return $out;
    }

    /** The raw-store mirror of {@see emitElemEncode}: `__mir_elem_encode_raw`
     *  boxes {@see $elemValReg} by the value's static kind when the buffer is
     *  CELL-hinted, and leaves it raw otherwise. */
    private function emitElemEncodeRaw(string $arrPtr, StoreElement $se): string
    {
        $kind = $this->elementHintCodeForType($se->value->type) ?? 0;
        // A NULL is the raw word 0: boxing it as a pointer kind yields the NULL
        // cell, where kind 0 would land a bare 0 (a float) among tagged cells.
        if ($kind === 0 && $se->value->type->kind === Type::KIND_NULL) {
            $kind = \Compile\MemoryAbi::ARRAY_ELEM_HINT_STR;
        }
        $enc = $this->ssa->allocReg();
        // The store as an EXPRESSION is the raw operand: the encoded word is boxed or raw by
        // the buffer's runtime hint, and a consumer reads the value in the node's static type.
        $this->elemRawReg = $this->elemValReg;
        $this->elemRawType = 'i64';
        $out = '  ' . $enc . ' = call i64 @__mir_elem_encode_raw(ptr ' . $arrPtr . ', i64 '
             . $this->elemValReg . ', i64 ' . (string)$kind . ', i64 '
             . ($se->array->type->element === null || $se->array->type->element->kind === Type::KIND_UNKNOWN ? '1' : '0') . ")\n";
        // Boxed or raw by the buffer's RUNTIME hint — a probe's answer, not a
        // static box, so the guard counts it as such.
        $this->markCellProbed($enc);
        $this->elemValReg = $enc;
        return $out;
    }

    /** Emit `flags = (flags & ~REPR_MASK) | code` on `$arrPtr` — stamp the
     *  element repr. Homogeneous, so overwrite (not OR) is exact. */
    private function emitReprStamp(string $arrPtr, int $code): string
    {
        $fo = (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET;
        $fp = $this->ssa->allocReg();
        $out  = '  ' . $fp . ' = getelementptr inbounds i8, ptr ' . $arrPtr . ', i64 ' . $fo . "\n";
        $fl = $this->ssa->allocReg();
        $out .= '  ' . $fl . ' = load i64, ptr ' . $fp . "\n";
        $cl = $this->ssa->allocReg();
        $out .= '  ' . $cl . ' = and i64 ' . $fl . ', ' . (string)(~\Compile\MemoryAbi::ARRAY_REPR_MASK) . "\n";
        $nw = $this->ssa->allocReg();
        $out .= '  ' . $nw . ' = or i64 ' . $cl . ', ' . (string)$code . "\n";
        $out .= '  store i64 ' . $nw . ', ptr ' . $fp . "\n";
        return $out;
    }

    /**
     * `$base` (when given) is the container being mutated: a local whose
     * reference OWNS one element ref per element hands that ref to the cow,
     * which consumes the reference — so the cow must give it back. Without it
     * `$s = $this->map; $s[$k] = v;` in a loop strands every key and value on
     * the source buffer ({@see UnifiedArrayRuntime::emitCowVariant}).
     */
    private function cowSymbolFor(Type $t, ?Node $base = null): string
    {
        $sym = $this->cowSymbolPlain($t);
        if ($base !== null && $base->kind === Node::KIND_LOAD_LOCAL
            && isset($this->frame->ownElemLocals[$base->name])
            && ($sym === '@__mir_array_cow_str' || $sym === '@__mir_array_cow_obj'
                || $sym === '@__mir_array_cow_cell')) {
            return \str_replace('_cow_', '_cow_ownel_', $sym);
        }
        // A SUPERGLOBAL cell is in the same regime: every reference it holds
        // was taken at the cell flavor (the restore in `contextSwitch` is an
        // element read co-owned by `__mir_array_retain_cell`) and every release
        // of it is the `ownel` one, so a plain cow — which clones with one ref
        // per element and drops the source's reference WITHOUT its element refs
        // — stranded one ref per element on every request whose `$_SERVER`
        // was parked before its first store, i.e. every request a server
        // serves from a task.
        // Only the raw-pointer channel: a base whose decl lifted to `cell`
        // reaches cow_cell too, but its references were taken by
        // `__mir_cell_retain` (tag 7 → rc-only) and are dropped by
        // `__mir_cell_drop`, so the `ownel` source drop would give back element
        // refs that reference never took.
        if ($base !== null && $sym === '@__mir_array_cow_cell'
            && ($t->isVec() || $t->isAssoc())
            && $this->superglobalCellBase($base)) {
            return '@__mir_array_cow_ownel_cell';
        }
        return $sym;
    }

    /**
     * Is `$base` a SUPERGLOBAL cell under the ownership contract — every
     * reference it holds taken at the cell flavor and every release the `ownel`
     * one ({@see EmitLlvmLocals::globalCellOwnIr})?
     */
    private function superglobalCellBase(Node $base): bool
    {
        if ($base->kind !== Node::KIND_LOAD_LOCAL) { return false; }
        if (!$this->isSuperglobalName($base->name)) { return false; }
        return ($this->locals->globalBacked[$base->name] ?? '') !== '';
    }

    private function cowSymbolPlain(Type $t): string
    {
        // A genuinely-CELL carrier holds boxed cells → cow_cell. An ERASED
        // (unknown) array/element carries RAW homogeneous elements stamped with
        // a repr code → the repr cow co-owns exactly what the repr release drops
        // (cow_cell's cell_retain no-ops on a raw ptr → the clone wouldn't
        // co-own and both owners would double-drop).
        if ($t->kind === Type::KIND_CELL) { return '@__mir_array_cow_cell'; }
        if ($t->kind === Type::KIND_UNKNOWN) { return '@__mir_array_cow'; }
        $el = $t->element;
        if ($el === null) { return '@__mir_array_cow'; }
        $ek = $el->kind;
        if ($ek === Type::KIND_CELL) { return '@__mir_array_cow_cell'; }
        if ($ek === Type::KIND_UNKNOWN) { return '@__mir_array_cow'; }
        if ($ek === Type::KIND_STRING) { return '@__mir_array_cow_str'; }
        if ($this->isRcObjElement($el)) { return '@__mir_array_cow_obj'; }
        return '@__mir_array_cow';
    }

    /**
     * An object element the array holds a COUNT of — the classification the
     * element hint makes, shared with every release / COW flavor so the two
     * never disagree. Not an `Ffi\Ptr` (a raw address: releasing it free()d a
     * malloc block the program still owned), a `#[Struct]` word, an enum case or
     * a closure env.
     */
    private function isRcObjElement(?Type $el): bool
    {
        if ($el === null || $el->kind !== Type::KIND_OBJ) { return false; }
        $cls = $el->class ?? '';
        if ($cls === 'Ffi\\Ptr') { return false; }
        if ($cls !== '' && isset($this->classes[$cls]) && $this->classes[$cls]->isStruct) { return false; }
        return !$this->isEnumClass($cls) && !$this->isClosureClass($cls);
    }

    /**
     * Element-type fallback for a StoreElement's retain / transfer decision.
     *
     * The destination's element type decides the DEPTH — but only for a value
     * that travels RAW. A cell-typed value is NaN-boxed (boxToCell co-owns its
     * payload), and retaining it as the element type would rc-bump the tagged
     * bits, not a pointer: `$_SERVER[$k] = $v` came back with a corrupted PATH.
     * An UNKNOWN value is raw, and that is the one the element type must cover
     * (`$out[] = $s` off a bare-`array` property, whose caller sees `Node[]`).
     */
    /** {@see \Compile\Mir\Ownership::erasedElemCopy} */
    private function erasedElemCopy(StoreElement $se): bool { return \Compile\Mir\Ownership::erasedElemCopy($se); }

    /** {@see \Compile\Mir\Ownership::storeRetainFallback} */
    private function storeRetainFallback(StoreElement $se): ?Type { return \Compile\Mir\Ownership::storeRetainFallback($se); }

    /** {@see \Compile\Mir\Ownership::storeElemDeCellifyType} */
    private function storeElemDeCellifyType(StoreElement $se): ?Type { return \Compile\Mir\Ownership::storeElemDeCellifyType($se); }

    /** {@see \Compile\Mir\Ownership::storeElemBoxesValue} — the one owner of which store arm NaN-boxes. */
    private function storeElemBoxesValue(StoreElement $se): bool { return \Compile\Mir\Ownership::storeElemBoxesValue($se); }

    /** {@see \Compile\Mir\Ownership::litBoxesValues} */
    private function litBoxesValues(ArrayLit $al): bool { return \Compile\Mir\Ownership::litBoxesValues($al); }

    /**
     * The VALUE half of an element store, shared by all four arms of
     * {@see emitStoreElementUnified}.
     *
     * The arms differ only in their KEY channel — which key they emit, how they
     * coerce it, which `__mir_array_set_*` they call and what they release
     * afterwards. What lands in the slot is decided by `$se` alone, so it is one
     * answer, not four. Keeping it one is a precondition for teaching the store
     * a new element representation: honoured in three arms and missed in the
     * fourth is a silent wrong answer, which is the shape
     * {@see \Compile\Mir\Passes\EmitLlvmArrays} has already paid for once
     * (see docs/design/reference-cells.md).
     *
     * The caller must have emitted its key FIRST — both halves write
     * {@see lastValue} and both can have side effects, so the order is PHP's
     * evaluation order and not an implementation detail.
     *
     * Leaves the value word in {@see elemValReg}.
     */
    private function emitStoreElemValue(StoreElement $se, bool $boxVal): string
    {
        $out = $this->emitNode($se->value);
        $savedValue = $this->lastValue;
        $savedValueType = $this->lastValueType;
        $this->elemRawReg = '';
        if ($boxVal) {
            // Keep the RAW word too: it is what the store yields as an
            // EXPRESSION. `$refs[$k] = $values[$k] = new R()` hands the inner
            // store's result to the outer one, whose value node is statically
            // `obj<R>` — given the BOXED word instead it read the rc header at
            // (tagged word - 8) and SIGSEGVed; for an int it stored the cell bits
            // under an int claim and `$refs['a']` read -4222124650659798.
            $this->elemRawReg = $savedValue;
            $this->elemRawType = $savedValueType;
            // A CELL slot keeps the payload BY POINTER — co-own it, exactly as
            // the cell array-literal path does. Without this the value is freed
            // by its source's release while the array still points at it:
            // `foreach (__mc_env() as $k => $v) { $out[$k] = $v; }` left every
            // $_SERVER value dangling the moment the temp subject was released.
            $out .= $this->retainCellPayload($se->value);
            $this->lastValue = $savedValue;
            $this->lastValueType = $savedValueType;
            $out .= $this->boxToCell($se->value->type, $se->value);
            $this->elemValReg = $this->lastValue;
            return $out;
        }
        // The WHOLE-array de-cellify, as {@see EmitLlvmLocals::emitStoreLocal}
        // does for a local: a cell-element array stored into a slot whose
        // element is a CONCRETE-element array (`$s->ref[$name] = $mask` with
        // `$mask` a `vec[cell]` over an `array<string, bool[]>`) is rebuilt
        // with each element unboxed. Stored as is, the typed reader took a boxed
        // `false` for a non-zero word — true. The rebuild CO-OWNS the elements
        // and an owned temp source goes back whole ({@see decellifyFromTemp});
        // the rebuilt +1 is the slot's outright, so no retain follows.
        $elT0 = $se->array->type->element ?? null;
        if ($elT0 !== null && $this->needsDeCellify($elT0, $se->value->type)) {
            $out .= $this->coerceToPtr();
            $deSrc = $this->lastValue;
            $out .= $this->emitCellArrayToTyped($elT0, true);
            $out .= $this->coerceToI64();
            $dv = $this->lastValue;
            $out .= $this->decellifyFromTemp($deSrc, $this->cellifySourceFlavor($se->value));
            $this->lastValue = $dv;
            $this->lastValueType = 'i64';
            $this->elemValReg = $dv;
            return $out;
        }
        $dcT = $this->storeElemDeCellifyType($se);
        if ($dcT !== null) { $out .= $this->unboxCellToType($dcT); }
        // An int (or bool) into a FLOAT slot is converted, not bit-stored —
        // the float-slot local rule ({@see EmitLlvmLocals::emitStoreLocal})
        // for an element: `$f[0] = 3` over `vec[float]` read back a denormal.
        $elT = $se->array->type->element ?? null;
        if ($dcT === null && $elT !== null && $elT->kind === Type::KIND_FLOAT
            && ($se->value->type->kind === Type::KIND_INT || $se->value->type->kind === Type::KIND_BOOL)) {
            $out .= $this->coerceToI64();
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = sitofp i64 ' . $this->lastValue . " to double\n";
            $this->lastValue = $d;
            $this->lastValueType = 'double';
        }
        $out .= $this->coerceToI64();
        $val = $this->lastValue;
        $fallback = $dcT ?? $this->storeRetainFallback($se);
        $retain = $this->rcRetainByType($se->value, $val, $fallback, 3);
        if ($retain === '' && $fallback === null && $this->erasedElemCopy($se)) {
            // An ERASED element COPY: both the value and the destination's
            // element channel are unknown, so `rcRetainByType` can name no
            // flavor and emitted NOTHING — the destination kept a BORROW.
            // `array_merge`'s `foreach ($arr as $k => $v) { $out[$k] = $v; }` is
            // the shape (its arrays are bare `array` by design, for call-site
            // element inference), and the merged array's elements were freed
            // under it the moment the source went away.
            //
            // The tag-dispatched retain is the mirror of `__mir_cell_drop`,
            // which is exactly what the release walk already uses on this same
            // erased channel. It is SELF-GUARDED — a word with no NaN tag, a
            // small payload, or no RC_TAG_MAGIC is left alone — so a raw slot
            // is a no-op rather than a misread.
            $saved = $this->lastValue;
            $savedT = $this->lastValueType;
            $retain = $this->retainCellPayload($se->value);
            $this->lastValue = $saved;
            $this->lastValueType = $savedT;
        }
        $out .= $retain;
        $this->elemValReg = $val;
        return $out;
    }

    /**
     * Whether an element of an array typed `$t` can hold a REFERENCE box
     * (`cell(REF, box)` after `$r = &$a[$k]`): only a slot that holds CELLS —
     * the promotion retypes the base to cell elements. A raw `int[]` word that
     * merely LOOKS like a REF tag (xxh128's accumulators are arbitrary 64-bit
     * values) was dereferenced as a box and faulted.
     */
    private function elemSlotMayHoldRef(Type $t): bool
    {
        if (!$t->isArray() || $t->isShape()) { return true; }
        $e = $t->element;
        return $e === null || $e->kind === Type::KIND_CELL || $e->kind === Type::KIND_UNKNOWN;
    }
    /**
     * Write THROUGH a reference already sitting in the element slot.
     *
     * `$refs = [&$a]; $refs[0] = 10;` assigns to `$a` — the element holds a
     * binding, and a store to it is a store to what it binds. Overwriting the
     * cell instead loses the reference silently, which is the class of answer
     * this epic exists to remove.
     *
     * Branch-free on purpose. The alternative is a two-way split with a `phi`
     * for the array pointer, in EVERY key arm; this keeps the four arms the
     * straight-line code {@see emitStoreElemValue} just finished making them.
     *
     *  - the value handed to the set call becomes the ORIGINAL cell when the
     *    slot holds a reference, so the binding survives the store;
     *  - the write lands in the box when it is a reference and in a scratch
     *    word when it is not. The dead store costs one word and is what buys
     *    the absence of a branch.
     *
     * `$cur` is the element as it is NOW (the caller emits the matching
     * `__mir_array_get_*`). Leaves the value to store in {@see elemValReg}.
     */
    private function emitElemWriteThrough(string $cur, string $val, bool $dropOld = false): string
    {
        $istag = $this->ssa->allocReg();
        $sh = $this->ssa->allocReg();
        $nib = $this->ssa->allocReg();
        $isr = $this->ssa->allocReg();
        $both = $this->ssa->allocReg();
        $mask = $this->ssa->allocReg();
        $boxp = $this->ssa->allocReg();
        $scratch = $this->ssa->allocReg();
        $dst = $this->ssa->allocReg();
        $keep = $this->ssa->allocReg();
        $out  = '  ' . $scratch . " = alloca i64\n";
        $out .= '  ' . $istag . ' = icmp ugt i64 ' . $cur . ", -4503599627370496\n";
        $out .= '  ' . $sh . ' = lshr i64 ' . $cur . ", 48\n";
        $out .= '  ' . $nib . ' = and i64 ' . $sh . ", 15\n";
        $out .= '  ' . $isr . ' = icmp eq i64 ' . $nib . ', '
              . (string)\Compile\MemoryAbi::CELL_TAG_REF . "\n";
        $out .= '  ' . $both . ' = and i1 ' . $istag . ', ' . $isr . "\n";
        $out .= '  ' . $mask . ' = and i64 ' . $cur . ', '
              . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $out .= '  ' . $boxp . ' = inttoptr i64 ' . $mask . " to ptr\n";
        $out .= '  ' . $dst . ' = select i1 ' . $both . ', ptr ' . $boxp
              . ', ptr ' . $scratch . "\n";
        // `$dropOld`: a whole-value store through the binding replaces what the
        // box owned, and `$val` already carries the count the box now keeps
        // ({@see emitStoreElemValue}). The scratch is zeroed so the non-ref path
        // gives back a word every release self-guards.
        $old = '';
        if ($dropOld) {
            $old = $this->ssa->allocReg();
            $out .= '  store i64 0, ptr ' . $scratch . "\n";
            $out .= '  ' . $old . ' = load i64, ptr ' . $dst . "\n";
        }
        $out .= '  store i64 ' . $val . ', ptr ' . $dst . "\n";
        if ($dropOld) { $out .= $this->rcReleaseReg($old, 'cell'); }
        $out .= '  ' . $keep . ' = select i1 ' . $both . ', i64 ' . $cur
              . ', i64 ' . $val . "\n";
        // The slot keeps either its own REF cell (a slot read) or the value.
        $this->markCellOpaque($cur);
        $this->joinCellProvenance([$cur, $val], $keep);
        $this->elemValReg = $keep;
        $this->elemWroteThroughRef = $both;
        return $out;
    }

    /**
     * Release the value the SLOT just lost — the other half of the retain
     * {@see emitStoreElemValue} took on the value it wrote.
     *
     * `$cur` is the element as it was BEFORE the set (the caller's
     * `__mir_array_get_*`), `$flavor` comes from the container's element type
     * ({@see EmitLlvm::elemSlotDropFlavor}). Emitted AFTER the set, so
     * `$a[$k] = $a[$k]` goes 1 → 2 → 1 rather than freeing itself, and a missing
     * key hands back 0, which every release helper self-guards.
     *
     * ⚠ When the slot held a REFERENCE cell the store wrote THROUGH it
     * ({@see emitElemWriteThrough}) and the slot lost NOTHING — the binding is
     * still there. Select the word to 0 in that case rather than branching: the
     * whole write-through path is deliberately branch-free.
     */
    private function emitElemSlotDrop(string $cur, string $flavor, string $arr): string
    {
        $word = $cur;
        if ($this->elemWroteThroughRef !== '') {
            $sel = $this->ssa->allocReg();
            $word = $sel;
            return '  ' . $sel . ' = select i1 ' . $this->elemWroteThroughRef
                 . ', i64 0, i64 ' . $cur . "\n"
                 . $this->elemSlotReleaseIr($word, $flavor, $arr);
        }
        return $this->elemSlotReleaseIr($word, $flavor, $arr);
    }

    /**
     * A raw store of a closure value into a closure-element slot — the store
     * whose count ({@see EmitLlvmMemory::rcRetainByType}'s closure arm: a
     * borrow is retained, a fresh literal / call result transfers) lets the
     * buffer claim {@see \Compile\MemoryAbi::ARRAY_REPR_CLO}.
     */
    private function closureElemStore(StoreElement $se): bool
    {
        $el = $se->array->type->element ?? null;
        // An ERASED container (`$a = []` before its first store has typed it)
        // counts a closure the same way; the stamp itself refuses a buffer
        // that holds anything it cannot vouch for.
        if ($el === null || (!$this->isClosureValueType($el) && $el->kind !== Type::KIND_UNKNOWN)) { return false; }
        if (!$se->array->type->isVec() && !$se->array->type->isAssoc()) { return false; }
        return $this->isClosureValueType($se->value->type);
    }

    /**
     * Release the word an element slot of `$arr` just gave up, by the slot's
     * drop flavor ({@see EmitLlvm::elemSlotDropFlavor}). A closure slot asks
     * the buffer whether it counted its closure words
     * ({@see \Compile\MemoryAbi::ARRAY_REPR_CLO}) instead of trusting the type.
     */
    private function elemSlotReleaseIr(string $word, string $flavor, string $arr): string
    {
        if ($flavor === 'clogated') {
            $this->rt->needsClosureRc = true;
            return '  call void @__mir_array_clo_drop(ptr ' . $arr . ', i64 ' . $word . ")\n";
        }
        if ($flavor === 'cell') {
            // The slot's word as the buffer's HINT describes it: a raw-hinted
            // buffer holds untagged payloads a cell drop would misread. A REF
            // word stays a REF: the slot owned its count on the box, not the
            // value behind it (a rebinding `$a[$k] = &$v` displaces one).
            $dec = $this->ssa->allocReg();
            return '  ' . $dec . ' = call i64 @__mir_elem_decode_slot(ptr ' . $arr . ', i64 ' . $word . ")\n"
                . $this->rcReleaseReg($dec, 'cell');
        }
        return $this->rcReleaseReg($word, $flavor);
    }

    /**
     * Hand back (in lastValue, as a ptr) the buffer `$a` names, SEPARATED from
     * every other holder at every level, top-down: the root copy-on-writes and
     * is written back, then each nested element is re-read out of its now
     * private parent, copy-on-writes and is written back into it. Bottom-up
     * does not work — an inner buffer held once by a SHARED parent has rc 1,
     * so its own COW keeps it and the write lands in the other holder too.
     */
    private function emitSeparatedArray(Node $a, bool $asCell): string
    {
        $out = '';
        if ($a->kind === Node::KIND_ARRAY_ACCESS) {
            $out .= $this->emitSeparatedArray($a->array, $a->array->type->kind === Type::KIND_CELL);
        }
        $out .= $this->emitNode($a);
        $out .= $this->arrayBaseToPtr($a->type);
        $cur = $this->lastValue;
        // An ABSENT level stays absent: writing a copy of nothing back would
        // create the key php's unset never creates.
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca ptr\n";
        $out .= '  store ptr ' . $cur . ', ptr ' . $slot . "\n";
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq ptr ' . $cur . ", null\n";
        $doL = $this->ssa->allocLabel('sep.do');
        $endL = $this->ssa->allocLabel('sep.end');
        $out .= '  br i1 ' . $isNull . ', label %' . $endL . ', label %' . $doL . "\n" . $doL . ":\n";
        $cow = $this->ssa->allocReg();
        $out .= '  ' . $cow . ' = call ptr ' . $this->cowSymbolFor($a->type, $a) . '(ptr ' . $cur . ")\n";
        $out .= $this->vecWriteBack($a, $cow, $asCell);
        $out .= '  store ptr ' . $cow . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n" . $endL . ":\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = load ptr, ptr ' . $slot . "\n";
        $this->lastValue = $res;
        $this->lastValueType = 'ptr';
        return $out;
    }

    private string $reloadedBase = '';

    /** @var array<string,bool> the current function's by-ref param names */
    private array $byRefParamNames = [];

    /**
     * A key or value that RUNS CODE may write the very BY-REF PARAM this store loaded
     * its buffer from — `$seen[$id] = walk($seen)` hands the caller's array down again
     * and the callee may grow or replace it. php reads the container after the value
     * is computed, so the base is loaded (and separated) again here; the buffer lands
     * in {@see $reloadedBase}, the old one when nothing could have moved it.
     */
    private function reloadStoreBase(StoreElement $se, bool $baseCell, string $arrPtr, string $cowFn): string
    {
        $this->reloadedBase = $arrPtr;
        if ($se->array->kind !== Node::KIND_LOAD_LOCAL || !isset($this->byRefParamNames[$this->loadLocalNameOf($se->array)])) { return ''; }
        if (!$this->nodeRunsCode($se->value) && !$this->nodeRunsCode($se->index)) { return ''; }
        $out = $this->emitNode($se->array);
        $out .= ($baseCell || $se->array->type->kind === Type::KIND_UNKNOWN) ? $this->cellToPtr() : $this->coerceToPtr();
        $cow = $this->ssa->allocReg();
        $out .= '  ' . $cow . ' = call ptr ' . $cowFn . '(ptr ' . $this->lastValue . ")\n";
        $out .= $this->vecWriteBack($se->array, $cow, $baseCell);
        $this->reloadedBase = $cow;
        return $out;
    }

    private function loadLocalNameOf(\Compile\Mir\LoadLocal $n): string { return $n->name; }

    private function nodeRunsCode(Node $n): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_CALL || $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL
            || $k === Node::KIND_INVOKE || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_NEW_DYN_OBJ) {
            return true;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($this->nodeRunsCode($c)) { return true; }
        }
        return false;
    }
    private function emitStoreElementUnified(StoreElement $se): string
    {
        // A `mixed`/cell base (mixed property / param holding an array) carries
        // the array pointer NaN-boxed — strip the tag to the payload ptr, and
        // re-box on write-back so the slot stays a valid array cell (mirrors the
        // read path in emitArrayAccessUnified). Without this the store inttoptr's
        // the boxed bits → SIGSEGV in __mir_array_append/set.
        $baseCell = $se->array->type->kind === Type::KIND_CELL;
        // A NESTED base is separated top-down ({@see emitSeparatedArray}): its
        // own COW alone kept an inner buffer that a SHARED parent held once, so
        // `$cp = $d; $d['a']['b']['c'] = 9;` wrote into `$cp` as well.
        $sepNested = $se->array->kind === Node::KIND_ARRAY_ACCESS && $this->unsetBaseIsWritable($se->array);
        if ($sepNested) {
            $out = $this->emitSeparatedArray($se->array, $baseCell);
        } else {
            $out = $this->emitNode($se->array);
            // An UNKNOWN base is a channel nobody typed: a caller may have handed it
            // a tagged cell (an untyped wrapper forwarding its cell param), and the
            // tag is not a pointer. Strip it (a no-op on a raw one); the write-back
            // below stores the raw buffer, which every unknown consumer accepts.
            $out .= ($baseCell || $se->array->type->kind === Type::KIND_UNKNOWN) ? $this->cellToPtr() : $this->coerceToPtr();
        }
        $arrPtr = $this->lastValue;
        // COW shared buffers (PHP array value semantics) before mutating. The
        // clone co-owns every key / value it now shares with the source, so the
        // variant must match the element type exactly the way the release
        // variant does — else the two buffers drop the same refs twice.
        // A STATIC property is a mutable shared slot exactly like the other two
        // (and {@see vecWriteBack} already threads the realloced buffer back
        // into its cell), so it COWs on the same terms.
        $cowFn = $this->cowSymbolFor($se->array->type, $se->array);
        if ($se->array->kind === Node::KIND_LOAD_LOCAL
            || $se->array->kind === Node::KIND_PROPERTY_ACCESS
            || $se->array->kind === Node::KIND_STATIC_PROP) {
            $cow = $this->ssa->allocReg();
            $out .= '  ' . $cow . ' = call ptr ' . $cowFn . '(ptr ' . $arrPtr . ")\n";
            $out .= $this->vecWriteBack($se->array, $cow, $baseCell);
            $arrPtr = $cow;
        } elseif ($se->array->kind === Node::KIND_ARRAY_ACCESS && !$sepNested) {
            $cow = $this->ssa->allocReg();
            $out .= '  ' . $cow . ' = call ptr ' . $cowFn . '(ptr ' . $arrPtr . ")\n";
            $arrPtr = $cow;
        }
        $isAppend = $se->index->kind === Node::KIND_NULL_CONST;
        $keyIsCell = !$isAppend && $this->keyRidesCellChannel($se->index);
        $keyIsString = !$isAppend && !$keyIsCell
            && ($se->index->type->kind === Type::KIND_STRING
                || $se->index->kind === Node::KIND_STRING_CONST);
        // A cell-element container (a KIND_CELL base, OR an assoc/vec whose
        // ELEMENT type is a cell) stores every value NaN-boxed — like the
        // literal path's $cellVals. Without it a read-back / var_dump misreads
        // a raw i64 as a tagged cell (`$e["s"]="hi"; $e["a"]=[1,2]`).
        $boxVal = $this->storeElemBoxesValue($se);
        // Release-before-overwrite for the ELEMENT slot: the value this store
        // displaces is one the slot itself owns, and nothing ever gave it back
        // ({@see \Compile\Debug::$rcElemSlotDrop}). An APPEND displaces nothing,
        // so only the keyed arms read the old word — and each of them already
        // reads it when reference cells are live, so the extra lookup is paid
        // only where the drop is what needs it.
        $dropFlavor = $isAppend ? '' : $this->elemSlotDropFlavor($se->array->type);
        // A REF-cell value (`$a[$k] = &$v`) REBINDS the slot: php replaces the
        // element's binding, it does not write through the reference the slot
        // held. So the old word is never read for write-through — but the slot
        // still gives it up: an owned value, or this slot's count on the box
        // (`__mir_cell_drop`'s REF arm), drops by the slot's flavor like any
        // overwrite.
        $rebinds = $se->value->kind === Node::KIND_REF_CELL;
        if ($rebinds) {
            $el = $se->array->type->element ?? null;
            $elKind = $el === null ? Type::KIND_UNKNOWN : $el->kind;
            if ($elKind !== Type::KIND_CELL && $elKind !== Type::KIND_UNKNOWN) {
                throw new \RuntimeException(
                    'unsupported: a reference into an element of a ' . $elKind
                    . '-elemented array (`$a[$k] = &$v`) — the element channel is raw and a '
                    . 'reference cell is not. See docs/design/reference-cells.md.'
                );
            }
        }
        $readsOld = $dropFlavor !== '' || (!$rebinds && $this->rt->needsRefCells);
        $this->elemWroteThroughRef = '';
        $next = $this->ssa->allocReg();
        if ($isAppend) {
            $out .= $this->emitStoreElemValue($se, $boxVal);
            $out .= $this->reloadStoreBase($se, $baseCell, $arrPtr, $cowFn);
            $arrPtr = $this->reloadedBase;
            $out .= $boxVal ? $this->emitElemEncode($arrPtr) : $this->emitElemEncodeRaw($arrPtr, $se);
            $val = $this->elemValReg;
            $out .= '  ' . $next . ' = call ptr @__mir_array_append(ptr ' . $arrPtr . ', i64 ' . $val . ")\n";
            if ($boxVal && ($se->value instanceof \Compile\Mir\Call)) {
                $out .= $this->emitReprStamp($next, \Compile\MemoryAbi::ARRAY_REPR_CELL);
            }
        } elseif ($keyIsCell) {
            $this->rt->needsCellKey = true;
            $out .= $this->emitNode($se->index);
            $out .= $this->coerceToI64();
            $key = $this->lastValue;
            $out .= $this->emitStoreElemValue($se, $boxVal);
            $out .= $this->reloadStoreBase($se, $baseCell, $arrPtr, $cowFn);
            $arrPtr = $this->reloadedBase;
            $out .= $boxVal ? $this->emitElemEncode($arrPtr) : $this->emitElemEncodeRaw($arrPtr, $se);
            $val = $this->elemValReg;
            $curE = '';
            if ($readsOld) {
                $curE = $this->ssa->allocReg();
                $out .= '  ' . $curE . ' = call i64 @__mir_array_get_cell(ptr ' . $arrPtr . ', i64 ' . $key . ")\n";
            }
            if ($this->rt->needsRefCells && !$rebinds && $this->elemSlotMayHoldRef($se->array->type)) {
                $out .= $this->emitElemWriteThrough($curE, $val, true);
                $val = $this->elemValReg;
            }
            $out .= '  ' . $next . ' = call ptr @__mir_array_set_cell(ptr ' . $arrPtr . ', i64 ' . $key . ', i64 ' . $val . ")\n";
            if ($dropFlavor !== '') { $out .= $this->emitElemSlotDrop($curE, $dropFlavor, $next); }
            // set_cell's string arm RETAINS the stored key exactly like set_str
            // below — release our own +1 on a FRESH key cell (a mixed-returning
            // call / concat used directly as `$o[f()] = v`), or every dynamic
            // string key leaks. Borrowed producers (local / element / property
            // reads) stay untouched, balanced by their owner's release; scalar
            // cells no-op inside cell_drop.
            $ik = $se->index->kind;
            if ($ik === Node::KIND_CALL || $ik === Node::KIND_METHOD_CALL
                || $ik === Node::KIND_STATIC_CALL || $ik === Node::KIND_INVOKE
                || $ik === Node::KIND_CONCAT || \Compile\Mir\BitOp::mintsFresh($se->index)) {
                $this->rt->needsRc = true;
                $this->rt->needsStrRc = true;
                $out .= '  call void @__mir_cell_drop(i64 ' . $key . ")\n";
            }
        } elseif ($keyIsString) {
            $out .= $this->emitNode($se->index);
            $out .= $this->coerceToPtr();
            $key = $this->lastValue;
            $out .= $this->emitStoreElemValue($se, $boxVal);
            $out .= $this->reloadStoreBase($se, $baseCell, $arrPtr, $cowFn);
            $arrPtr = $this->reloadedBase;
            $out .= $boxVal ? $this->emitElemEncode($arrPtr) : $this->emitElemEncodeRaw($arrPtr, $se);
            $val = $this->elemValReg;
            $curE = '';
            if ($readsOld) {
                $curE = $this->ssa->allocReg();
                $out .= '  ' . $curE . ' = call i64 @__mir_array_get_str(ptr ' . $arrPtr . ', ptr ' . $key . $this->litKeyHashArgs($se->index) . ")\n";
            }
            if ($this->rt->needsRefCells && !$rebinds && $this->elemSlotMayHoldRef($se->array->type)) {
                $out .= $this->emitElemWriteThrough($curE, $val, true);
                $val = $this->elemValReg;
            }
            $out .= '  ' . $next . ' = call ptr @__mir_array_set_str(ptr ' . $arrPtr . ', ptr ' . $key . ', i64 ' . $val . $this->litKeyHashArgs($se->index) . ")\n";
            if ($dropFlavor !== '') { $out .= $this->emitElemSlotDrop($curE, $dropFlavor, $next); }
            // set_str RETAINS the stored key (append) — release our own +1 on a
            // fresh key temp (`$m["k".$i]`), or it leaks (borrowed locals/literals
            // stay untouched, balanced by their own later release). Without this the
            // string keys of a reassigned/dropped map are never reclaimed.
            $out .= $this->concatTempRelease($se->index, $key);
        } else {
            $out .= $this->emitNode($se->index);
            $out .= $this->coerceToI64();
            $idx = $this->lastValue;
            $out .= $this->emitStoreElemValue($se, $boxVal);
            $out .= $this->reloadStoreBase($se, $baseCell, $arrPtr, $cowFn);
            $arrPtr = $this->reloadedBase;
            $out .= $boxVal ? $this->emitElemEncode($arrPtr) : $this->emitElemEncodeRaw($arrPtr, $se);
            $val = $this->elemValReg;
            $curE = '';
            if ($readsOld) {
                $curE = $this->ssa->allocReg();
                $out .= '  ' . $curE . ' = call i64 @__mir_array_get_int(ptr ' . $arrPtr . ', i64 ' . $idx . ")\n";
            }
            if ($this->rt->needsRefCells && !$rebinds && $this->elemSlotMayHoldRef($se->array->type)) {
                $out .= $this->emitElemWriteThrough($curE, $val, true);
                $val = $this->elemValReg;
            }
            $out .= '  ' . $next . ' = call ptr @__mir_array_set_int(ptr ' . $arrPtr . ', i64 ' . $idx . ', i64 ' . $val . ")\n";
            if ($dropFlavor !== '') { $out .= $this->emitElemSlotDrop($curE, $dropFlavor, $next); }
        }
        // A boxed store into a level that did not exist yet: the cow of an absent
        // nested level is NULL, `__mir_elem_encode` has no buffer to stamp, and
        // the set/append below mints the buffer — so it comes back unstamped
        // with a cell inside, and a typed reader trusts the raw claim.
        if ($boxVal && $se->array->kind === Node::KIND_ARRAY_ACCESS) {
            $out .= $this->emitElemHintStamp($next, \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL);
        }
        // Stamp the element repr on the persisted buffer ($next may be a
        // realloced / promoted / deimmortalised buffer) so the plain repr
        // release/retain/cow drop/co-own this erased array's raw elements.
        $reprCode = $this->erasedReprCode($se);
        // The SHAPE hint is stamped whatever the ownership answer was: an
        // erased store describes the value it just wrote, a concrete container
        // describes its declared element, and a boxed (cell) store says so.
        $hint = null;
        if ($reprCode !== null) {
            $hint = $this->hintForReprCode($reprCode);
        } elseif ($boxVal) {
            // `__mir_elem_encode` already stamped the buffer CELL.
            $hint = null;
        } else {
            $et = $se->array->type->element;
            if ($et !== null && $et->kind !== Type::KIND_UNKNOWN) {
                $hint = $this->elementHintCodeForType($et);
            } else {
                // An ERASED container is described by what actually lands in
                // it, and a value with no describable shape (a scalar, or an
                // erased word) CLEARS the hint rather than leaving a stale one:
                // a mixed array whose last claim was STR would hand a reader an
                // integer to dereference.
                $hint = $this->elementHintCodeForType($se->value->type);
                if ($hint === null) { $hint = 0; }
            }
        }
        // A raw store records what it wrote — unless the buffer turned out to be
        // CELL-hinted at run time, in which case the value went in boxed and the
        // description stands ({@see emitElemEncodeRaw}). A boxed store's
        // description was settled by `__mir_elem_encode` itself.
        if ($hint !== null) {
            $out .= '  call void @__mir_elem_stamp_raw(ptr ' . $next . ', i64 ' . (string)$hint
                  . ', i64 ' . (string)($reprCode ?? 0) . ")\n";
        }
        // A raw closure slot took its own count on the value just stored (a
        // borrow retained, a fresh one transferred); the buffer records that
        // it owns its closure words when that is true of all of them.
        if (!$boxVal && !$rebinds && $this->closureElemStore($se)) {
            $out .= '  call void @__mir_array_clo_stamp(ptr ' . $next . ")\n";
        }
        $out .= $this->vecWriteBack($se->array, $next, $baseCell);
        $this->noteCellSinkStored($val);
        // The store as an EXPRESSION is the value in the node's own static
        // type, not the word the slot took: a boxing store yields the raw
        // operand, or a chained `$a[$k] = $b[$k] = v` reads a cell as a value.
        if ($this->elemRawReg !== '') {
            $this->lastValue = $this->elemRawReg;
            $this->lastValueType = $this->elemRawType;
        } else {
            $this->lastValue = $val;
            $this->lastValueType = 'i64';
        }
        return $out;
    }
}
