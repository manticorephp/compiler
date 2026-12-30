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
 * Value emission: arithmetic, comparison, casts, concatenation, and the
 * box / unbox / coercion machinery that moves a value between its raw form and a
 * tagged cell.
 *
 * A trait on the one {@see EmitLlvm} host — the split is by concern, so a reader
 * opens the file for the thing they are looking at instead of scrolling one
 * 8k-line class. State stays on the host and its collaborators.
 */
trait EmitLlvmExpr
{
    /**
     * String runtime for `.`:
     *   __mir_int_to_str(i64) -> ptr   — decimal text via snprintf
     *   __mir_concat(ptr,ptr) -> ptr   — strlen+malloc+memcpy×2 (+NUL)
     * Keys/strings are NUL-terminated C strings, matching echo (%s)
     * and the assoc strcmp keys.
     */
    /**
     * NaN-boxing helpers (subset). 48-bit payload, 4-bit tag at bit 48,
     * NaN header 0xFFF0000000000000. TAG_INT=1. Mirrors the AST
     * backend's TaggedValues so box/unbox/tag round-trip identically.
     */
    /**
     * `__manticore_box_int` / `__manticore_unbox_int` — int↔cell boxing. An int
     * in [-2^47, 2^47) fits the 48-bit payload (tag INT=1); a WIDER int is
     * heap-boxed and tagged BIGINT=5 (tagBits 0xFFF5.. = -3096224743817216), so
     * a 64-bit int survives a cell round-trip. The box is counted like any cell
     * payload ({@see \Compile\MemoryAbi::CELL_TAG_BIGINT}): a fresh one carries
     * the +1 its cell owns. Emitted under a broad gate (boxIntRuntime is
     * called by the render helpers too — they call unbox_int for the int arm).
     */
    private function boxIntRuntime(): string
    {
        $out  = "\ndefine i64 @__manticore_box_int(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %s = shl i64 %v, 16\n";
        $out .= "  %se = ashr i64 %s, 16\n";
        $out .= "  %fits = icmp eq i64 %se, %v\n";
        $out .= "  br i1 %fits, label %inl, label %heap\n";
        $out .= "inl:\n";
        $out .= "  %m = and i64 %v, 281474976710655\n";
        $out .= "  %b = or i64 %m, -4222124650659840\n";
        $out .= "  ret i64 %b\n";
        $out .= "heap:\n";
        $out .= "  %p = call ptr @malloc(i64 " . (string)\Compile\MemoryAbi::BIGINT_BOX_SIZE . ")\n";
        $out .= "  store i64 1, ptr %p\n";
        $out .= "  %vp = getelementptr inbounds i8, ptr %p, i64 " . (string)\Compile\MemoryAbi::BIGINT_BOX_VALUE_OFFSET . "\n";
        $out .= "  store i64 %v, ptr %vp\n";
        $out .= "  %pi = ptrtoint ptr %vp to i64\n";
        $out .= "  %pm = and i64 %pi, 281474976710655\n";
        $out .= "  %pb = or i64 %pm, -3096224743817216\n";
        $out .= "  ret i64 %pb\n";
        $out .= "}\n";
        $out .= "define i64 @__manticore_unbox_int(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %sh = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %sh, 15\n";
        $out .= "  %big = icmp eq i64 %nib, 5\n";
        $out .= "  br i1 %big, label %fromheap, label %inl\n";
        $out .= "fromheap:\n";
        $out .= "  %pm = and i64 %v, 281474976710655\n";
        $out .= "  %hp = inttoptr i64 %pm to ptr\n";
        $out .= "  %hv = load i64, ptr %hp\n";
        $out .= "  ret i64 %hv\n";
        $out .= "inl:\n";
        $out .= "  %s = shl i64 %v, 16\n";
        $out .= "  %r = ashr i64 %s, 16\n";
        $out .= "  ret i64 %r\n";
        $out .= "}\n";
        return $out;
    }

    private function taggedRuntime(): string
    {
        // PAYLOAD_MASK = 0xFFFFFFFFFFFF = 281474976710655
        // tagBits(int) = (1<<48)|0xFFF0000000000000 = -4222124650659840
        // box_int/unbox_int live in boxIntRuntime() (broader gate).
        $out = '';
        // __manticore_tag: a tagged cell has header bits > 0xFFF0000000000000
        // (int=0xFFF1 … object=0xFFF8); anything else (a finite double, ±Inf,
        // canonical NaN) is a raw double → synthetic FLOAT tag 6.
        // __manticore_deref: a REF cell (nibble 9) is a POINTER TO the value, so
        // every consumer of a cell has to see through it first. Reading `$r`
        // yields what `$r` refers to — php has no way to spell "the reference
        // itself" in an rvalue, which is why this is a deref and not a tag arm.
        //
        // ⚠ UNCONDITIONAL, like the arm below it. Both bodies are `linkonce_odr`
        // ({@see EmitLlvm::linkonceRuntime}) and coalesce with stdlib.o's copy,
        // so a version of them that depends on whether THIS module happens to
        // hold a reference would give the linker two different bodies for one
        // symbol — the trap {@see \Compile\Debug::$pool} documents.
        $out .= "define i64 @__manticore_deref(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %dtag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  %dsh = lshr i64 %v, 48\n";
        $out .= "  %dnib = and i64 %dsh, 15\n";
        $out .= "  %disref = icmp eq i64 %dnib, "
              . (string)\Compile\MemoryAbi::CELL_TAG_REF . "\n";
        $out .= "  %dboth = and i1 %dtag, %disref\n";
        $out .= "  br i1 %dboth, label %box, label %plain\n";
        $out .= "box:\n";
        $out .= "  %dm = and i64 %v, "
              . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $out .= "  %dp = inttoptr i64 %dm to ptr\n";
        $out .= "  %dx = load i64, ptr %dp\n";
        $out .= "  ret i64 %dx\n";
        $out .= "plain:\n";
        $out .= "  ret i64 %v\n";
        $out .= "}\n";
        $out .= "define i64 @__manticore_tag(i64 %v) {\n";
        $out .= "entry:\n";
        // A reference reports the tag of what it REFERS TO: `is_int($refs[0])`
        // is a question about the target, never about the binding.
        $out .= "  %v0 = call i64 @__manticore_deref(i64 %v)\n";
        $out .= "  %istag = icmp ugt i64 %v0, -4503599627370496\n";
        $out .= "  %s = lshr i64 %v0, 48\n";
        $out .= "  %nibr = and i64 %s, 15\n";
        // BIGINT (nibble 5, a heap-boxed int) is an INT for every tag consumer.
        $out .= "  %is5 = icmp eq i64 %nibr, 5\n";
        $out .= "  %nib = select i1 %is5, i64 1, i64 %nibr\n";
        $out .= "  %t = select i1 %istag, i64 %nib, i64 6\n";
        $out .= "  ret i64 %t\n";
        $out .= "}\n";
        // box_bool: (v & 1) | tagBits(BOOL=2)
        $out .= "define i64 @__manticore_box_bool(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %m = and i64 %v, 1\n";
        $out .= "  %b = or i64 %m, -3940649673949184\n";
        $out .= "  ret i64 %b\n";
        $out .= "}\n";
        // box_null: pure header + tag(NULL=3)
        $out .= "define i64 @__manticore_box_null() {\n";
        $out .= "entry:\n";
        $out .= '  ret i64 ' . (string)\Compile\MemoryAbi::CELL_NULL . "\n";
        $out .= "}\n";
        // box_ptr: (ptrtoint(p) & PAYLOAD_MASK) | tagBits(PTR=4). A 0 pointer
        // can only be a `?string` null (a real string ptr is never 0) → box as
        // NULL so var_dump / echo / json_encode of a null `?T` don't deref 0.
        $out .= "define i64 @__manticore_box_ptr(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %i = ptrtoint ptr %p to i64\n";
        $out .= "  %nz = icmp eq i64 %i, 0\n";
        $out .= "  br i1 %nz, label %nul, label %box\n";
        $out .= "nul:\n";
        $out .= "  ret i64 -3659174697238528\n";
        $out .= "box:\n";
        $out .= "  %m = and i64 %i, 281474976710655\n";
        $out .= "  %b = or i64 %m, -3377699720527872\n";
        $out .= "  ret i64 %b\n";
        $out .= "}\n";
        // box_float: canonical NaN-boxing — a real double IS its own 64 bits
        // (lossless), stored raw. A NaN is canonicalized to the quiet-NaN
        // 0x7FF8000000000000 so it can never collide with a tagged cell (whose
        // header is 0xFFF1..0xFFF8, all > 0xFFF0000000000000). Tag dispatch
        // (see __manticore_tag) treats any i64 NOT in the tagged range as a
        // raw double → synthetic FLOAT tag 6.
        $out .= "define i64 @__manticore_box_float(double %f) {\n";
        $out .= "entry:\n";
        $out .= "  %i = bitcast double %f to i64\n";
        $out .= "  %isnan = fcmp uno double %f, %f\n";
        $out .= "  %dlo = icmp ugt i64 %i, " . (string)\Compile\MemoryAbi::FLOAT_DENORM_MIN_BITS . "\n";
        $out .= "  %dhi = icmp ult i64 %i, " . (string)(\Compile\MemoryAbi::CELL_PAYLOAD_MASK + 1) . "\n";
        $out .= "  %dnm = and i1 %dlo, %dhi\n";
        $out .= "  %dti = or i64 %i, " . (string)\Compile\MemoryAbi::FLOAT_DENORM_TAG . "\n";
        $out .= "  %bi = select i1 %dnm, i64 %dti, i64 %i\n";
        $out .= "  %b = select i1 %isnan, i64 9221120237041090560, i64 %bi\n";
        $out .= "  ret i64 %b\n";
        $out .= "}\n";
        // box_array: (ptrtoint(p) & PAYLOAD_MASK) | tagBits(ARRAY=7). 0 → NULL
        // (a `?array` null; a real array ptr is never 0).
        $out .= "define i64 @__manticore_box_array(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %i = ptrtoint ptr %p to i64\n";
        $out .= "  %nz = icmp eq i64 %i, 0\n";
        $out .= "  br i1 %nz, label %nul, label %box\n";
        $out .= "nul:\n";
        $out .= "  ret i64 -3659174697238528\n";
        $out .= "box:\n";
        $out .= "  %m = and i64 %i, 281474976710655\n";
        $out .= "  %b = or i64 %m, -2533274790395904\n";
        $out .= "  ret i64 %b\n";
        $out .= "}\n";
        // box_object: (ptrtoint(p) & PAYLOAD_MASK) | tagBits(OBJECT=8). 0 → NULL
        // (a `?Obj` null; a real object ptr is never 0).
        $out .= "define i64 @__manticore_box_object(ptr %p) {\n";
        $out .= "entry:\n";
        $out .= "  %i = ptrtoint ptr %p to i64\n";
        $out .= "  %nz = icmp eq i64 %i, 0\n";
        $out .= "  br i1 %nz, label %nul, label %box\n";
        $out .= "nul:\n";
        $out .= "  ret i64 -3659174697238528\n";
        $out .= "box:\n";
        $out .= "  %m = and i64 %i, 281474976710655\n";
        $out .= "  %b = or i64 %m, -2251799813685248\n";
        $out .= "  ret i64 %b\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * Emit IR deciding whether the raw i64 $v could be a heap pointer worth
     * probing at `ptr-8` for an allocator tag. Two bounds, and both are needed:
     *
     *  - `> 0xFFFF` rejects a small int / bool / null riding an erased slot —
     *    `inttoptr 1` then loads at 0xFFFF…F9. This is the house predicate
     *    (`__mir_cell_drop` and siblings, {@see \Compile\Runtime\UnifiedArrayRuntime}).
     *  - `< 2^48` rejects a raw DOUBLE. Under canonical NaN boxing an unboxed
     *    word IS its double bit pattern, so a cell slot holding 3.14 carries
     *    0x40091EB851EB851F — above every userspace address, and dereferencing
     *    it faults. Userspace pointers fit 48 bits on both arm64 and x86_64.
     *
     * The result reg is left in {@see $plausiblePtrReg} (no by-ref out-param —
     * that pattern miscompiles under self-host).
     */
    private function plausiblePtrIr(string $v): string
    {
        $lo = $this->ssa->allocReg();
        $hi = $this->ssa->allocReg();
        $ok = $this->ssa->allocReg();
        $this->plausiblePtrReg = $ok;
        return '  ' . $lo . ' = icmp ugt i64 ' . $v . ", 65535\n"
            . '  ' . $hi . ' = icmp ult i64 ' . $v . ", 281474976710656\n"
            . '  ' . $ok . ' = and i1 ' . $lo . ', ' . $hi . "\n";
    }

    /**
     * Emit IR reducing an i64 carrier of UNKNOWN repr to "a pointer to an array,
     * or the empty-array zero word". Same classification as `is_array` over an
     * erased operand: a NaN-boxed value answers on its tag and is untagged; a raw
     * one is accepted only when the allocator stamped an array magic at ptr-8.
     *
     * A `foreach` needs this because it cannot assume its base is an array. A
     * CELL base was previously untagged unconditionally, so a cell holding an
     * OBJECT was walked as an array: symfony's Table merges a TableSeparator in
     * among the row arrays, and `foreach ($rows[$line] as ...)` read the object's
     * memory as an array header and iterated 6034 times before it ran off the
     * page (php iterates a property-less object zero times).
     *
     * ⚠ Anything that is not an array yields the EMPTY array, i.e. zero
     * iterations. That matches php for a property-less object, and is what the
     * symfony case needs, but php would iterate a public-property object or drive
     * an Iterator. A statically-typed Traversable/Generator still takes the real
     * object path in {@see emitForeach}; only an ERASED one degrades to empty.
     *
     * The result reg is left in {@see $arrayPtrReg}.
     */
    private function arrayPtrOrEmptyIr(string $v): string
    {
        $slot = $this->ssa->allocReg();
        $out  = '  ' . $slot . " = alloca ptr\n";
        $out .= '  store ptr @__mir_zero_word, ptr ' . $slot . "\n";
        $boxL = $this->ssa->allocLabel('fa.box');
        $rawL = $this->ssa->allocLabel('fa.raw');
        $chkL = $this->ssa->allocLabel('fa.rawchk');
        $useL = $this->ssa->allocLabel('fa.use');
        $endL = $this->ssa->allocLabel('fa.end');
        $isBox = $this->ssa->allocReg();
        $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $v . ", -4503599627370496\n";
        $out .= '  br i1 ' . $isBox . ', label %' . $boxL . ', label %' . $rawL . "\n";
        $out .= $boxL . ":\n";
        $out .= $this->cellTagIr($v);
        $isArr = $this->ssa->allocReg();
        $out .= '  ' . $isArr . ' = icmp eq i64 ' . $this->cellTagReg . ", 7\n";
        $pay = $this->ssa->allocReg();
        $out .= '  ' . $pay . ' = and i64 ' . $v . ", 281474976710655\n";
        $payP = $this->ssa->allocReg();
        $out .= '  ' . $payP . ' = inttoptr i64 ' . $pay . " to ptr\n";
        $selP = $this->ssa->allocReg();
        $out .= '  ' . $selP . ' = select i1 ' . $isArr
              . ', ptr ' . $payP . ", ptr @__mir_zero_word\n";
        $out .= '  store ptr ' . $selP . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $rawL . ":\n";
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
        foreach ([\Compile\MemoryAbi::ARRAY_TAG_MAGIC, \Compile\MemoryAbi::ARRAY_TAG_ARENA,
                  \Compile\MemoryAbi::ASSOC_TAG_MAGIC] as $magic) {
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $tw . ', ' . (string)$magic . "\n";
            if ($prev === null) { $prev = $eq; continue; }
            $or = $this->ssa->allocReg();
            $out .= '  ' . $or . ' = or i1 ' . $prev . ', ' . $eq . "\n";
            $prev = $or;
        }
        $out .= '  br i1 ' . $prev . ', label %' . $useL . ', label %' . $endL . "\n";
        $out .= $useL . ":\n";
        $out .= '  store ptr ' . $rp . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = load ptr, ptr ' . $slot . "\n";
        $this->arrayPtrReg = $res;
        return $out;
    }

    /**
     * Emit IR computing the 4-bit cell tag of $v into a fresh SSA reg, with
     * canonical-NaN-boxing semantics: an i64 NOT in the tagged range
     * (> 0xFFF0000000000000) is a raw double → synthetic FLOAT tag 6. Mirrors
     * {@see taggedRuntime}'s `__manticore_tag` for the inline cell-tag checks
     * (instanceof / `=== null` / `=== false` / string-compare) so a raw-double
     * cell is never misread as a tagged value of a colliding nibble. The
     * computed tag SSA reg is left in {@see $cellTagReg} (no by-ref out-param —
     * that pattern miscompiles under self-host).
     */
    private function cellTagIr(string $v): string
    {
        // A REF cell must be seen through before its tag means anything, and a
        // deref is a LOAD — it cannot be folded into the select chain below.
        // Rather than split ~20 caller basic blocks (several of which emit their
        // own labels around this, e.g. {@see arrayPtrOrEmptyIr}), defer to the
        // runtime body that already has to be ref-aware for ODR reasons.
        //
        // The inline form therefore stays the FAST PATH and the runtime stays
        // its AUTHORITY, instead of the two being mirrors that can drift. IR is
        // byte-identical for every program that holds no reference.
        if ($this->rt->needsRefCells) {
            $this->rt->needsTagged = true;
            $tagr = $this->ssa->allocReg();
            $this->cellTagReg = $tagr;
            return '  ' . $tagr . ' = call i64 @__manticore_tag(i64 ' . $v . ")\n";
        }
        $istag = $this->ssa->allocReg();
        $ts = $this->ssa->allocReg();
        $nib = $this->ssa->allocReg();
        $tag = $this->ssa->allocReg();
        $this->cellTagReg = $tag;
        $nibr = $this->ssa->allocReg();
        $is5 = $this->ssa->allocReg();
        return '  ' . $istag . ' = icmp ugt i64 ' . $v . ", -4503599627370496\n"
            . '  ' . $ts . ' = lshr i64 ' . $v . ", 48\n"
            . '  ' . $nibr . ' = and i64 ' . $ts . ", 15\n"
            . '  ' . $is5 . ' = icmp eq i64 ' . $nibr . ", 5\n"
            . '  ' . $nib . ' = select i1 ' . $is5 . ', i64 1, i64 ' . $nibr . "\n"
            . '  ' . $tag . ' = select i1 ' . $istag . ', i64 ' . $nib . ", i64 6\n";
    }

    /**
     * Runtime dispatch for a `mixed`/cell array key (e.g. ArrayAccess
     * `offsetGet/Set` with a `mixed $key`). A PHP array key is int OR string,
     * decided at runtime; the static get/set/isset/unset helpers are typed, so
     * {@see cellKeyDispatch} casts the key and routes to the matching one.
     */
    private function cellKeyRuntime(): string
    {
        // [name, return, params, string-key call, int-key call]. `%kp` / `%ki`
        // are the normalised key ({@see cellKeyDispatch}).
        $helpers = [
            ['__mir_array_set_cell', 'ptr', 'ptr %arr, i64 %k, i64 %val',
                'call ptr @__mir_array_set_str(ptr %arr, ptr %kp, i64 %val, i64 0, i64 0)',
                'call ptr @__mir_array_set_int(ptr %arr, i64 %ki, i64 %val)'],
            ['__mir_array_get_cell', 'i64', 'ptr %arr, i64 %k',
                'call i64 @__mir_array_get_str(ptr %arr, ptr %kp, i64 0, i64 0)',
                'call i64 @__mir_array_get_int(ptr %arr, i64 %ki)'],
            ['__mir_array_lookup_cell', 'ptr', 'ptr %arr, i64 %k',
                'call ptr @__mir_array_lookup_str(ptr %arr, ptr %kp, i64 0, i64 0)',
                'call ptr @__mir_array_lookup_int(ptr %arr, i64 %ki)'],
            // Key PRESENCE (a NULL value counts) — `array_key_exists`.
            ['__mir_array_isset_cell', 'i64', 'ptr %arr, i64 %k',
                'call i64 @__mir_array_isset_str(ptr %arr, ptr %kp, i64 0, i64 0)',
                'call i64 @__mir_array_isset_int(ptr %arr, i64 %ki)'],
            // `&$a[$k]` as a STORABLE reference with a CELL key — `$k` off a
            // foreach over a `mixed` array (the deepclone witness).
            ['__mir_array_ref_box_cell', 'ptr', 'ptr %slot, i64 %k',
                'call ptr @__mir_array_ref_box_str(ptr %slot, ptr %kp)',
                'call ptr @__mir_array_ref_box(ptr %slot, i64 %ki)'],
            ['__mir_array_unset_cell', 'void', 'ptr %arr, i64 %k',
                'call void @__mir_array_unset_str(ptr %arr, ptr %kp)',
                'call void @__mir_array_unset_int(ptr %arr, i64 %ki)'],
            // The relocating form, for a base the caller can write back: an int
            // key on a PACKED buffer has to promote first
            // ({@see UnifiedArrayRuntime::emitUnsetAt}).
            ['__mir_array_unset_cell_at', 'ptr', 'ptr %arr, i64 %k',
                'call ptr @__mir_array_unset_str_at(ptr %arr, ptr %kp)',
                'call ptr @__mir_array_unset_at(ptr %arr, i64 %ki)'],
            // Where a live by-ref foreach's element went after the body
            // ({@see EmitLlvmControl::emitForeach}); -1 when the body removed it.
            ['__mir_array_pos_cell', 'i64', 'ptr %arr, i64 %k',
                'call i64 @__mir_array_pos_str(ptr %arr, ptr %kp, i64 0, i64 0)',
                'call i64 @__mir_array_pos_int(ptr %arr, i64 %ki)'],
        ];
        $out = '';
        foreach ($helpers as $h) {
            $out .= "\ndefine " . $h[1] . ' @' . $h[0] . '(' . $h[2] . ") {\n" . $this->cellKeyDispatch();
            foreach (['s' => $h[3], 'i' => $h[4]] as $lbl => $call) {
                $out .= $lbl . ":\n";
                $out .= $h[1] === 'void'
                    ? '  ' . $call . "\n  ret void\n"
                    : '  %r' . $lbl . ' = ' . $call . "\n  ret " . $h[1] . ' %r' . $lbl . "\n";
            }
            $out .= "}\n";
        }
        return $out;
    }

    /**
     * The shared prologue of the `*_cell` key helpers: php's array-key cast of
     * a `mixed` key `%k`. A string (tag 4) lands in `%s` with `%kp`; NULL is
     * the key "" (`%s` too); an int / bigint, a bool (0/1) and a float
     * (truncated; NaN / out of range → 0, `zend_dval_to_lval`) land in `%i`
     * with `%ki`. Keys carry no rc here (offset interning is the array's
     * concern). The int key is de-boxed via `__mir_ckey_unbox_int` (always
     * emitted with the array runtime) so a heap-bigint key past 2^47
     * round-trips instead of truncating to 48 bits.
     */
    private function cellKeyDispatch(): string
    {
        $empty = 'getelementptr inbounds (i8, ptr @.cstr.empty, i64 '
            . (string)\Compile\MemoryAbi::STRING_HEADER_SIZE . ')';
        return "entry:\n"
            . "  %istag = icmp ugt i64 %k, " . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n"
            . "  %ts = lshr i64 %k, 48\n  %nib = and i64 %ts, 15\n"
            . "  %tag = select i1 %istag, i64 %nib, i64 6\n"
            . "  switch i64 %tag, label %iint [ i64 4, label %sptr i64 3, label %snull i64 2, label %ibool i64 6, label %idbl ]\n"
            . "sptr:\n  %pp = and i64 %k, " . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n  %kp0 = inttoptr i64 %pp to ptr\n  br label %s0\n"
            . "snull:\n  br label %s0\n"
            . "s0:\n  %kp = phi ptr [ %kp0, %sptr ], [ " . $empty . ", %snull ]\n  br label %s\n"
            . "iint:\n  %ki0 = call i64 @__mir_ckey_unbox_int(i64 %k)\n  br label %i0\n"
            . "ibool:\n  %kb = and i64 %k, 1\n  br label %i0\n"
            . "idbl:\n" . \Compile\Mir\RuntimeLibrary::denormDecodeIr('%kdec', '%k', 'dn') . "  %kf = bitcast i64 %kdec to double\n"
            . "  %klo = fcmp oge double %kf, 0xC3E0000000000000\n"
            . "  %khi = fcmp olt double %kf, 0x43E0000000000000\n"
            . "  %kin = and i1 %klo, %khi\n"
            . "  %kfs = select i1 %kin, double %kf, double 0.0\n"
            . "  %kd0 = fptosi double %kfs to i64\n"
            // A zero exponent is a raw non-negative int a producer left in the
            // cell, not a float: keep the word (the pre-normalisation answer).
            . "  %kex = lshr i64 %k, 52\n  %kraw = icmp eq i64 %kex, 0\n"
            . "  %kd = select i1 %kraw, i64 %k, i64 %kd0\n  br label %i0\n"
            . "i0:\n  %ki = phi i64 [ %ki0, %iint ], [ %kb, %ibool ], [ %kd, %idbl ]\n  br label %i\n";
    }

    /**
     * `echo` of a NaN-boxed cell — dispatch on the 4-bit tag and print
     * with PHP echo semantics: int decimal, float %g, true → "1",
     * false / null → nothing, ptr (string) → %s.
     */
    private function taggedEchoRuntime(): string
    {
        $out  = "\n@.tagstr.true = private unnamed_addr constant [2 x i8] c\"1\\00\", align 1\n";
        $out .= "@.tagstr.array = private unnamed_addr constant [6 x i8] c\"Array\\00\", align 1\n";
        $out .= "define void @__manticore_echo_tagged(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  %ts = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %ts, 15\n";
        $out .= "  %tag = select i1 %istag, i64 %nib, i64 6\n";
        $out .= "  switch i64 %tag, label %asint [\n";
        $out .= "    i64 2, label %asbool\n";
        $out .= "    i64 3, label %asnull\n";
        $out .= "    i64 4, label %asptr\n";
        $out .= "    i64 6, label %asfloat\n";
        $out .= "    i64 7, label %asarray\n";
        $out .= "  ]\n";
        $out .= "asarray:\n";
        $out .= "  call void @__mir_out_write(ptr @.tagstr.array, i64 5)\n";
        $out .= "  ret void\n";
        $out .= "asint:\n";
        $out .= "  %i = call i64 @__manticore_unbox_int(i64 %v)\n";
        $out .= "  call void @__mir_out_int(i64 %i)\n";
        $out .= "  ret void\n";
        $out .= "asbool:\n";
        $out .= "  %bb = and i64 %v, 1\n";
        $out .= "  %istrue = icmp ne i64 %bb, 0\n";
        $out .= "  br i1 %istrue, label %bt, label %bdone\n";
        $out .= "bt:\n";
        $out .= "  call void @__mir_out_write(ptr @.tagstr.true, i64 1)\n";
        $out .= "  ret void\n";
        $out .= "bdone:\n";
        $out .= "  ret void\n";
        $out .= "asnull:\n";
        $out .= "  ret void\n";
        $out .= "asptr:\n";
        $out .= "  %pp = and i64 %v, 281474976710655\n";
        $out .= "  %p = inttoptr i64 %pp to ptr\n";
        // __mir_out_str, not printf("%s"): a boxed string is a headered string
        // like any other, and the format render stopped at its first NUL — a
        // binary value in a `mixed` array echoed truncated, silently.
        $out .= "  call void @__mir_out_str(ptr %p)\n";
        $out .= "  ret void\n";
        $out .= "asfloat:\n";
        $out .= \Compile\Mir\RuntimeLibrary::denormDecodeIr('%vdec', '%v', 'dn') . "  %fd = bitcast i64 %vdec to double\n";
        // PHP-formatted (echo scientific form is "1.0E+20", not C's "1e+20").
        $out .= "  call void @__mir_out_float(double %fd)\n";
        $out .= "  ret void\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * `(string)` of a NaN-boxed cell → a fresh NUL-terminated string.
     * int → decimal, float → %.14g, true → "1", false/null → "", ptr →
     * the string itself, array → "Array".
     */
    /**
     * `__manticore_cell_to_strptr` — a cell at a typed-`string` boundary.
     *
     * A tagged INT (inline tag 1 / heap tag 5), BOOL (2) or a FLOAT renders — the
     * kinds whose payload is not a pointer and would arrive as a bare number
     * (key 0 → NULL). Everything else takes the plain payload strip, which is
     * what this boundary always did: null must stay a NULL pointer (a `?string`
     * consumer tests the pointer), an array/object cell is not this function's
     * business, and — the reason UNTAGGED cannot render — a `cell`-typed slot
     * often carries a RAW string pointer at runtime (an erased prelude body
     * hands raw values to an FCC trampoline whose params are declared cell).
     * An untagged word with a nonzero top 16 bits is a FLOAT (a raw pointer has
     * them clear: its double reading is a denormal) and renders as php does; an
     * untagged word below 2^48 stays a pointer.
     */
    private function cellToStrPtrRuntime(): string
    {
        $out  = "\ndefine ptr @__manticore_cell_to_strptr(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  %ts = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %ts, 15\n";
        $out .= "  %e1 = icmp eq i64 %nib, 1\n";
        $out .= "  %e5 = icmp eq i64 %nib, 5\n";
        $out .= "  %e2 = icmp eq i64 %nib, 2\n";
        $out .= "  %o1 = or i1 %e1, %e5\n";
        $out .= "  %o2 = or i1 %o1, %e2\n";
        $out .= "  %tagged = and i1 %istag, %o2\n";
        $out .= "  %untag = xor i1 %istag, true\n";
        $out .= "  %hi = icmp ne i64 %ts, 0\n";
        $out .= "  %isflt = and i1 %untag, %hi\n";
        $out .= "  %scalar = or i1 %tagged, %isflt\n";
        $out .= "  br i1 %scalar, label %render, label %strip\n";
        $out .= "strip:\n";
        $out .= "  %m = and i64 %v, 281474976710655\n";
        $out .= "  %p = inttoptr i64 %m to ptr\n";
        $out .= "  ret ptr %p\n";
        $out .= "render:\n";
        $out .= "  %s = call ptr @__manticore_tagged_to_str(i64 %v)\n";
        $out .= "  ret ptr %s\n";
        $out .= "}\n";
        // The string-PARAMETER boundary: a Stringable object renders through the
        // program's soft __toString hook (null hook or a null answer = not
        // Stringable: the plain strip stays). Not folded into the function above:
        // emitPtrArg also reaches it for an object bound to a builtin's POINTER
        // argument (__mc_refl_of), where rendering would replace the object.
        $out .= "\ndefine ptr @__manticore_cell_to_strptr_s(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  %ts = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %ts, 15\n";
        $out .= "  %e8 = icmp eq i64 %nib, 8\n";
        $out .= "  %isobj = and i1 %istag, %e8\n";
        $out .= "  %hk = load ptr, ptr @__mir_obj_to_str_soft_hook\n";
        $out .= "  %hkn = icmp ne ptr %hk, null\n";
        $out .= "  %tryo = and i1 %isobj, %hkn\n";
        $out .= "  br i1 %tryo, label %objtry, label %plain\n";
        $out .= "objtry:\n";
        $out .= "  %os = call ptr %hk(i64 %v)\n";
        $out .= "  %osn = icmp eq ptr %os, null\n";
        $out .= "  br i1 %osn, label %plain, label %objret\n";
        $out .= "objret:\n";
        $out .= "  ret ptr %os\n";
        $out .= "plain:\n";
        $out .= "  %pl = call ptr @__manticore_cell_to_strptr(i64 %v)\n";
        $out .= "  ret ptr %pl\n";
        $out .= "}\n";
        // The typed string boundary's i64 form, and which part of it the caller owns (a rendered
        // scalar; 0 for the cell's own pointer): one call each per site instead of 1 + 3 lines.
        $out .= "\ndefine i64 @__manticore_cell_to_strw(i64 %v) {\nentry:\n"
            . "  %p = call ptr @__manticore_cell_to_strptr_s(i64 %v)\n  %r = ptrtoint ptr %p to i64\n  ret i64 %r\n}\n";
        $out .= "\ndefine i64 @__manticore_cell_str_own(i64 %v, i64 %r) {\nentry:\n"
            . "  %pm = and i64 %v, " . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n"
            . "  %ne = icmp ne i64 %r, %pm\n  %o = select i1 %ne, i64 %r, i64 0\n  ret i64 %o\n}\n";
        return $out;
    }

    private function taggedToStrRuntime(): string
    {
        $this->rt->needsIntStr = true;
        $this->libcExtra['snprintf'] = 'declare i32 @snprintf(ptr, i64, ptr, ...)';
        $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
        // Headered so a (string)-cast result (which may be one of these
        // literals or a heap int/float string) is safe to retain/release.
        $out  = "\n" . $this->strGlobalDef('@.ts.one', '1');
        $out .= $this->strGlobalDef('@.ts.empty', '');
        $out .= $this->strGlobalDef('@.ts.array', 'Array');
        $out .= "define ptr @__manticore_tagged_to_str(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  %ts = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %ts, 15\n";
        $out .= "  %tag = select i1 %istag, i64 %nib, i64 6\n";
        $out .= "  switch i64 %tag, label %asint [\n";
        $out .= "    i64 2, label %asbool\n";
        $out .= "    i64 3, label %asnull\n";
        $out .= "    i64 4, label %asptr\n";
        $out .= "    i64 6, label %asfloat\n";
        $out .= "    i64 7, label %asarray\n";
        $out .= "    i64 8, label %asobj\n";
        $out .= "  ]\n";
        // An object: this body is shared by every module, so it cannot name the
        // program's classes. The main module publishes its `__mir_obj_to_str` in
        // the hook ({@see emitMain}); none = no __toString class anywhere.
        $out .= "asobj:\n";
        $out .= "  %oh = load ptr, ptr @__mir_obj_to_str_hook\n";
        $out .= "  %ohn = icmp eq ptr %oh, null\n";
        $out .= "  br i1 %ohn, label %asint, label %ohcall\n";
        $out .= "ohcall:\n";
        $out .= "  %os = call ptr %oh(i64 %v)\n";
        $out .= "  ret ptr %os\n";
        $out .= "asint:\n";
        $out .= "  %i = call i64 @__manticore_unbox_int(i64 %v)\n";
        $out .= "  %is = call ptr @__mir_int_to_str(i64 %i)\n";
        $out .= "  ret ptr %is\n";
        $out .= "asbool:\n";
        $out .= "  %bb = and i64 %v, 1\n";
        $out .= "  %istrue = icmp ne i64 %bb, 0\n";
        $out .= "  %bsel = select i1 %istrue, ptr " . $this->strSymBytes('@.ts.one')
              . ", ptr " . $this->strSymBytes('@.ts.empty') . "\n";
        $out .= "  ret ptr %bsel\n";
        $out .= "asnull:\n";
        $out .= "  ret ptr " . $this->strSymBytes('@.ts.empty') . "\n";
        $out .= "asptr:\n";
        $out .= "  %pp = and i64 %v, 281474976710655\n";
        $out .= "  %pptr = inttoptr i64 %pp to ptr\n";
        $out .= "  ret ptr %pptr\n";
        $out .= "asfloat:\n";
        $out .= \Compile\Mir\RuntimeLibrary::denormDecodeIr('%vdec', '%v', 'dn') . "  %fd = bitcast i64 %vdec to double\n";
        // PHP `(string)` scientific form is "1.0E+20", not C's "1e+20".
        $out .= "  %fbuf = call ptr @__mir_float_to_str(double %fd)\n";
        $out .= "  ret ptr %fbuf\n";
        $out .= "asarray:\n";
        $out .= "  ret ptr " . $this->strSymBytes('@.ts.array') . "\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * `__mir_str_to_int(s)` — php's `(int)$string`: the leading integer via
     * strtol, unless the numeric prefix continues as a FLOAT literal (`.`, `e`,
     * `E` right after the digits — `"1e3"`, `"1.9"`), in which case the
     * prefix is parsed as a double and truncated, as php has done since 7.1
     * (`(int)"1e3"` is 1000, not 1). Every string→int coercion in the tree
     * (the cast, integer arithmetic on a string operand, the tagged cast) goes
     * through here.
     */
    private function strToIntRuntime(): string
    {
        $out  = "\ndefine i64 @__mir_str_to_int(ptr %s) {\n";
        $out .= "entry:\n";
        $out .= "  %endp = alloca ptr\n";
        $out .= "  %iv = call i64 @strtol(ptr %s, ptr %endp, i32 10)\n";
        $out .= "  %e = load ptr, ptr %endp\n";
        $out .= "  %c = load i8, ptr %e\n";
        $out .= "  %isdot = icmp eq i8 %c, 46\n";
        $out .= "  %ise = icmp eq i8 %c, 101\n";
        $out .= "  %isE = icmp eq i8 %c, 69\n";
        $out .= "  %f1 = or i1 %isdot, %ise\n";
        $out .= "  %f2 = or i1 %f1, %isE\n";
        $out .= "  br i1 %f2, label %asflt, label %done\n";
        $out .= "asflt:\n";
        $out .= "  %d = call double @__mir_php_strtod(ptr %s, ptr null)\n";
        $out .= "  %fi = fptosi double %d to i64\n";
        $out .= "  ret i64 %fi\n";
        $out .= "done:\n";
        $out .= "  ret i64 %iv\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * `(int)$cell` — convert a NaN-boxed value to i64 by tag: int → the payload
     * int, bool → 0/1, null → 0, string → strtol(base 10), float → truncate,
     * array → 1 if non-empty else 0 (PHP semantics). Objects don't reach here
     * (PHP forbids the cast). Mirrors {@see taggedToStrRuntime}.
     */
    private function taggedToIntRuntime(): string
    {
        $this->rt->needsStrtol = true;
        $out  = "\ndefine i64 @__manticore_tagged_to_int_slow(i64 %v) noinline {\n";
        $out .= "entry:\n";
        $out .= "  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  %ts = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %ts, 15\n";
        $out .= "  %tag = select i1 %istag, i64 %nib, i64 6\n";
        $out .= "  switch i64 %tag, label %asint [\n";
        $out .= "    i64 2, label %asbool\n";
        $out .= "    i64 3, label %asnull\n";
        $out .= "    i64 4, label %asstr\n";
        $out .= "    i64 6, label %asfloat\n";
        $out .= "    i64 7, label %asarray\n";
        $out .= "  ]\n";
        $out .= "asint:\n";
        $out .= "  %i = call i64 @__manticore_unbox_int(i64 %v)\n";
        $out .= "  ret i64 %i\n";
        $out .= "asbool:\n";
        $out .= "  %bb = and i64 %v, 1\n";
        $out .= "  ret i64 %bb\n";
        $out .= "asnull:\n";
        $out .= "  ret i64 0\n";
        $out .= "asstr:\n";
        $out .= "  %sp = and i64 %v, 281474976710655\n";
        $out .= "  %sptr = inttoptr i64 %sp to ptr\n";
        $out .= "  %sv = call i64 @__mir_str_to_int(ptr %sptr)\n";
        $out .= "  ret i64 %sv\n";
        $out .= "asfloat:\n";
        $out .= \Compile\Mir\RuntimeLibrary::denormDecodeIr('%vdec', '%v', 'dn') . "  %fd = bitcast i64 %vdec to double\n";
        $out .= "  %fi = fptosi double %fd to i64\n";
        $out .= "  ret i64 %fi\n";
        $out .= "asarray:\n";
        $out .= "  %ap = and i64 %v, 281474976710655\n";
        $out .= "  %aptr = inttoptr i64 %ap to ptr\n";
        $out .= $this->arrayLiveCountIr();
        $out .= "  %ane = icmp ne i64 %alen, 0\n";
        $out .= "  %az = zext i1 %ane to i64\n";
        $out .= "  ret i64 %az\n";
        $out .= "}\n";
        // The inline int case: a 0xFFF1-tagged word is its sign-extended payload.
        $out .= "\ndefine i64 @__manticore_tagged_to_int(i64 %v) alwaysinline {\n";
        $out .= "entry:\n  %hi = lshr i64 %v, 48\n  %isint = icmp eq i64 %hi, 65521\n  br i1 %isint, label %fast, label %slow\n";
        $out .= "fast:\n  %s = shl i64 %v, 16\n  %r = ashr i64 %s, 16\n  ret i64 %r\n";
        $out .= "slow:\n  %x = call i64 @__manticore_tagged_to_int_slow(i64 %v)\n  ret i64 %x\n}\n";
        return $out;
    }

    /**
     * Why a cell cannot become an `int` parameter / return value: 0 it can, 1 it
     * is null, 2 an array, 3 a string with no numeric prefix (php's TypeError;
     * a leading-numeric string still coerces). Called before
     * {@see cellToIntArgRuntime}, which would answer 0 for all of them.
     */
    private function cellIntBadRuntime(): string
    {
        $m = (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK;
        // Inline only the untagged / int test; the string scan is out of line
        // (inlined whole it was ~450K lines of the Laravel IR).
        $o  = "\ndefine i32 @__manticore_cell_int_bad(i64 %v) alwaysinline {\n";
        $o .= "entry:\n  %hi = lshr i64 %v, 48\n  %isint = icmp eq i64 %hi, 65521\n  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $o .= "  %nt = xor i1 %istag, true\n  %fast = or i1 %isint, %nt\n  br i1 %fast, label %ok, label %slow\n";
        $o .= "ok:\n  ret i32 0\nslow:\n  %r = call i32 @__manticore_cell_int_bad_slow(i64 %v)\n  ret i32 %r\n}\n";
        $o .= "\ndefine i32 @__manticore_cell_int_bad_slow(i64 %v) noinline {\n";
        $o .= "entry:\n  %hi = lshr i64 %v, 48\n  br label %tagged\n";
        $o .= "tagged:\n  %nib = and i64 %hi, 15\n  switch i64 %nib, label %ok [\n    i64 3, label %null\n    i64 7, label %arr\n    i64 4, label %str\n  ]\n";
        $o .= "ok:\n  ret i32 0\nnull:\n  ret i32 1\narr:\n  ret i32 2\n";
        $o .= "str:\n  %sp = and i64 %v, " . $m . "\n  %sptr = inttoptr i64 %sp to ptr\n  br label %ws\n";
        $o .= "ws:\n  %p = phi ptr [ %sptr, %str ], [ %p1, %wsn ]\n  %c = load i8, ptr %p\n";
        $o .= "  %t = sub i8 %c, 9\n  %le = icmp ule i8 %t, 4\n  %sps = icmp eq i8 %c, 32\n  %w = or i1 %le, %sps\n  br i1 %w, label %wsn, label %sign\n";
        $o .= "wsn:\n  %p1 = getelementptr i8, ptr %p, i64 1\n  br label %ws\n";
        $o .= "sign:\n  %pl = icmp eq i8 %c, 43\n  %mi = icmp eq i8 %c, 45\n  %sg = or i1 %pl, %mi\n  br i1 %sg, label %sgn, label %chk\n";
        $o .= "sgn:\n  %p2 = getelementptr i8, ptr %p, i64 1\n  %c2 = load i8, ptr %p2\n  br label %chk\n";
        $o .= "chk:\n  %cc = phi i8 [ %c, %sign ], [ %c2, %sgn ]\n  %d = sub i8 %cc, 48\n  %isd = icmp ule i8 %d, 9\n  %isdot = icmp eq i8 %cc, 46\n  %good = or i1 %isd, %isdot\n  br i1 %good, label %ok, label %bad\n";
        $o .= "bad:\n  ret i32 3\n}\n";
        return $o;
    }

    /**
     * A cell reaching an `int` parameter or return: php's coercive typing, not
     * a bare unbox. A STRING cell parses (`int $min` handed Finder's `'1'` depth
     * target read the string's ADDRESS), a BOOL is 0/1, and every other word
     * takes the plain unbox it always did — deliberately not {@see
     * taggedToIntRuntime}, which reads an untagged word as a double, and a raw
     * int still reaches cell slots ({@see \Compile\Mir\Passes\EmitLlvm::plausiblePtrIr}).
     */
    private function cellToIntArgRuntime(): string
    {
        $out  = "\ndefine i64 @__manticore_cell_to_int_arg_slow(i64 %v) noinline {\n";
        $out .= "entry:\n";
        $out .= "  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  br i1 %istag, label %tagged, label %plain\n";
        $out .= "tagged:\n";
        $out .= "  %ts = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %ts, 15\n";
        $out .= "  switch i64 %nib, label %plain [\n";
        $out .= "    i64 2, label %asbool\n";
        $out .= "    i64 4, label %asstr\n";
        $out .= "  ]\n";
        $out .= "asbool:\n";
        $out .= "  %bb = and i64 %v, 1\n";
        $out .= "  ret i64 %bb\n";
        $out .= "asstr:\n";
        $out .= "  %sp = and i64 %v, " . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $out .= "  %sptr = inttoptr i64 %sp to ptr\n";
        $out .= "  %sv = call i64 @__mir_str_to_int(ptr %sptr)\n";
        $out .= "  ret i64 %sv\n";
        $out .= "plain:\n";
        $out .= "  %i = call i64 @__manticore_unbox_int(i64 %v)\n";
        $out .= "  ret i64 %i\n";
        $out .= "}\n";
        // The inline int case: a 0xFFF1-tagged word is its sign-extended payload.
        $out .= "\ndefine i64 @__manticore_cell_to_int_arg(i64 %v) alwaysinline {\n";
        $out .= "entry:\n  %hi = lshr i64 %v, 48\n  %isint = icmp eq i64 %hi, 65521\n  br i1 %isint, label %fast, label %slow\n";
        $out .= "fast:\n  %s = shl i64 %v, 16\n  %r = ashr i64 %s, 16\n  ret i64 %r\n";
        $out .= "slow:\n  %x = call i64 @__manticore_cell_to_int_arg_slow(i64 %v)\n  ret i64 %x\n}\n";
        return $out;
    }

    /**
     * NaN-boxed cell → double (numeric context for float arithmetic / `/`).
     * int → sitofp, bool → 0/1, null → 0.0, string → strtod, float → its bits,
     * array → non-empty?1:0. Mirrors {@see taggedToIntRuntime} but yields a
     * double so `$x / 2` and float arithmetic over a cell operand are exact
     * instead of bitcasting the tagged bits.
     */
    private function taggedToFloatRuntime(): string
    {
        $out  = "\ndefine double @__manticore_tagged_to_double(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  %ts = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %ts, 15\n";
        $out .= "  %tag = select i1 %istag, i64 %nib, i64 6\n";
        $out .= "  switch i64 %tag, label %asint [\n";
        $out .= "    i64 2, label %asbool\n";
        $out .= "    i64 3, label %asnull\n";
        $out .= "    i64 4, label %asstr\n";
        $out .= "    i64 6, label %asfloat\n";
        $out .= "    i64 7, label %asarray\n";
        $out .= "  ]\n";
        $out .= "asint:\n";
        $out .= "  %i = call i64 @__manticore_unbox_int(i64 %v)\n";
        $out .= "  %id = sitofp i64 %i to double\n";
        $out .= "  ret double %id\n";
        $out .= "asbool:\n";
        $out .= "  %bb = and i64 %v, 1\n";
        $out .= "  %bd = sitofp i64 %bb to double\n";
        $out .= "  ret double %bd\n";
        $out .= "asnull:\n";
        $out .= "  ret double 0.0\n";
        $out .= "asstr:\n";
        $out .= "  %sp = and i64 %v, 281474976710655\n";
        $out .= "  %sptr = inttoptr i64 %sp to ptr\n";
        $out .= "  %sv = call double @__mir_php_strtod(ptr %sptr, ptr null)\n";
        $out .= "  ret double %sv\n";
        $out .= "asfloat:\n";
        $out .= \Compile\Mir\RuntimeLibrary::denormDecodeIr('%vdec', '%v', 'dn') . "  %fd = bitcast i64 %vdec to double\n";
        $out .= "  ret double %fd\n";
        $out .= "asarray:\n";
        $out .= "  %ap = and i64 %v, 281474976710655\n";
        $out .= "  %aptr = inttoptr i64 %ap to ptr\n";
        $out .= $this->arrayLiveCountIr();
        $out .= "  %ane = icmp ne i64 %alen, 0\n";
        $out .= "  %az = uitofp i1 %ane to double\n";
        $out .= "  ret double %az\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * `__manticore_tagged_compare(a, b) -> i64` (-1 / 0 / +1) — a runtime,
     * tag-dispatched ordering of two NaN-boxed cells (PHP-ish `<=>` semantics for
     * the common homogeneous cases). Both string → strcmp; both int → signed int
     * compare (no double-precision loss on large ints); otherwise numeric compare
     * via the double promotion. Used when both operands of an ordering compare are
     * statically CELL (guaranteed boxed) — e.g. sorting `array_keys` output or an
     * erased mixed array, where a raw int compare would order string keys by
     * pointer. Callers do `icmp <pred> result, 0`.
     */
    /** True when any class in the module extends $cls (transitively). A variable
     *  typed `C` may then hold a subclass at runtime, whose class identity and
     *  extra properties the static property unroll can't see — PHP compares the
     *  RUNTIME classes, so the unroll would be a guess. */
    private function classHasSubclass(string $cls): bool
    {
        foreach ($this->classes as $cd) {
            $p = $cd->parent;
            $depth = 0;
            // `isset`, NOT `$pd = … ?? null` + `$pd === null`: a `ClassDef|null`
            // local types as NON-null and the native self-build leaves its slot
            // un-zeroed, so the null test reads garbage and `->parent` walks it.
            // (The compiler SIGSEGV'd on the first class with a parent.)
            while ($p !== '' && $depth < 32) {
                if ($p === $cls) { return true; }
                if (!isset($this->classes[$p])) { break; }
                $p = $this->classes[$p]->parent;
                $depth = $depth + 1;
            }
        }
        return false;
    }

    /**
     * Tag a raw value as a cell WITHOUT rebuilding an array's elements, unlike
     * boxToCell (which deep-copies a raw vec into a cell vec). Sound only where
     * the consumer can't inspect the elements — PHP's mixed rows (array vs bool,
     * array vs scalar) settle on emptiness or on "an array is greater" and never
     * look inside. `$this->lastValue` carries the operand in / the cell out.
     */
    private function shallowBoxToCell(Type $t): string
    {
        $this->rt->needsTagged = true;
        if ($this->isEnumType($t)) {
            // A case is an ORDINAL; its cell is the case SINGLETON. box_object
            // of the ordinal handed every tagged consumer a tiny int as an
            // object pointer.
            $out = $this->coerceToI64();
            $pp = '';
            $out .= $this->emitEnumSingletonPtr((string)$t->class, $this->lastValue, $pp);
            $this->lastValue = $pp;
            $this->lastValueType = 'ptr';
            return $out . $this->shallowBoxCall('ptr', '@__manticore_box_object');
        }
        return match ($t->kind) {
            Type::KIND_CELL, Type::KIND_UNKNOWN => $this->coerceToI64(),
            Type::KIND_ARRAY  => $this->shallowBoxCall('ptr', '@__manticore_box_array'),
            // An object UNION is the same bare object pointer as `obj<C>`; the
            // int arm below boxed its ADDRESS as a number.
            Type::KIND_OBJ, Type::KIND_UNION
                              => $this->shallowBoxCall('ptr', '@__manticore_box_object'),
            Type::KIND_STRING => $this->shallowBoxCall('ptr', '@__manticore_box_ptr'),
            Type::KIND_FLOAT  => $this->shallowBoxCall('double', '@__manticore_box_float'),
            Type::KIND_BOOL   => $this->shallowBoxCall('i64', '@__manticore_box_bool'),
            Type::KIND_NULL   => $this->shallowBoxNull(),
            default           => $this->shallowBoxCall('i64', '@__manticore_box_int'),
        };
    }

    private function shallowBoxNull(): string
    {
        $r = $this->ssa->allocReg();
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return '  ' . $r . " = call i64 @__manticore_box_null()\n";
    }

    private function shallowBoxCall(string $argTy, string $fn): string
    {
        $out = $argTy === 'ptr' ? $this->coerceToPtr()
            : ($argTy === 'double' ? $this->coerceTo('double') : $this->coerceToI64());
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 ' . $fn . '(' . $argTy . ' ' . $this->lastValue . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Element-kind tags for the array compare runtime. An array's element
     * REPRESENTATION is a compile-time property (a `vec[int]` holds raw i64s, a
     * `vec[cell]` holds NaN-boxed cells), and a raw element can NOT be
     * tag-inspected — a large or negative int masquerades as a boxed pointer
     * (the same trap __mir_array_copy_cells documents). So each call site passes
     * the kind of each side's elements and the runtime normalizes to a cell.
     */
    private const EK_CELL   = 0;
    private const EK_INT    = 1;
    private const EK_FLOAT  = 2;
    private const EK_STRING = 3;
    private const EK_BOOL   = 4;
    /** The element is a RAW nested array; the next nibble up describes ITS
     *  elements (a `vec[vec[int]]` is 5 | (EK_INT << 4)). A raw inner array
     *  can't be recovered from a tag, so the chain carries every level. */
    private const EK_ARRAY  = 5;
    /** The static kind is unknown — the array came through a CELL — so each
     *  element is decoded by its BUFFER's hint (`__mir_elem_decode`). Reading
     *  those words as cells (EK_CELL) compared a raw-hinted `['k' => true]`
     *  unequal to itself. */
    private const EK_HINT   = 6;
    /** A RAW object pointer (a plain class, not an enum ordinal, a struct, a
     *  closure env or a foreign pointer): boxed as an object so the tagged
     *  compare runs php's object compare on it — `[$x] == [$y]` was identity. */
    private const EK_OBJ    = 7;
    /** Not a representation the array compare runtime can normalize. */
    private const EK_NONE   = -1;

    /**
     * Encode a static element type as a chain of 4-bit {@see EK_CELL} kinds
     * (LSB = this level) for the array compare runtime, or {@see EK_NONE} when
     * some level isn't a representation the runtime can normalize (an object
     * element in a RAW array) — the caller then keeps the old pointer-identity
     * path. Returns a SENTINEL rather than null on purpose: a `?int` local is
     * typed `null|int`, and the native self-build leaves that slot un-zeroed, so
     * a `!== null` test reads garbage — it fired the array path on an `int`
     * property and handed __mir_array_loose_eq the raw value 1 as a pointer.
     */
    /** Identity-compared elements (enum / closure) match only the very same class on both sides. */
    private function idElemMismatch(?Type $a, ?Type $b): bool
    {
        $ia = $a !== null && $a->kind === Type::KIND_OBJ && ($this->isEnumClass($a->class ?? '') || $this->isClosureClass($a->class ?? ''));
        $ib = $b !== null && $b->kind === Type::KIND_OBJ && ($this->isEnumClass($b->class ?? '') || $this->isClosureClass($b->class ?? ''));
        if (!$ia && !$ib) { return false; }
        return !($ia && $ib) || $a->class !== $b->class;
    }

    private function elemChainOf(?Type $t, int $depth = 0): int
    {
        if ($t === null || $depth > 12) {
            return self::EK_NONE;
        }
        if ($t->kind === Type::KIND_ARRAY) {
            $inner = $this->elemChainOf($t->element, $depth + 1);
            if ($inner === self::EK_NONE) { return self::EK_NONE; }
            return self::EK_ARRAY | ($inner << 4);
        }
        if ($t->kind === Type::KIND_OBJ) {
            $cls = $t->class ?? '';
            // an enum case (ordinal word) and a closure env (pointer word) are equal
            // only when identical: compare the raw words as ints
            if ($this->isEnumClass($cls) || $this->isClosureClass($cls)) { return self::EK_INT; }
            if ($this->objTypeIsStruct($t) || $cls === 'Ffi\\Ptr') {
                return self::EK_NONE;
            }
            return self::EK_OBJ;
        }
        return match ($t->kind) {
            Type::KIND_CELL, Type::KIND_UNKNOWN => self::EK_CELL,
            Type::KIND_INT                      => self::EK_INT,
            Type::KIND_FLOAT                    => self::EK_FLOAT,
            Type::KIND_STRING                   => self::EK_STRING,
            Type::KIND_BOOL                     => self::EK_BOOL,
            default                             => self::EK_NONE,
        };
    }

    /**
     * Two element chains are comparable only if a RAW nested array on one side
     * meets a raw nested array on the other. A raw inner array facing a CELL
     * would be boxed and handed to the tagged comparator, which assumes the
     * "erased ⟹ cell" invariant and would read the raw side's elements as
     * cells. Reject that pairing and let the caller fall back.
     */
    private function chainsComparable(int $a, int $b): bool
    {
        for ($i = 0; $i < 16; $i++) {
            $na = ($a >> ($i * 4)) & 15;
            $nb = ($b >> ($i * 4)) & 15;
            if ($na === 0 && $nb === 0) {
                return true;
            }
            if (($na === self::EK_ARRAY) !== ($nb === self::EK_ARRAY)) {
                // A raw array facing a CELL (an erased `list<T>` / array_map /
                // json_decode result holding the same arrays boxed): the runtime
                // recurses into the pair itself, the raw side by the rest of its
                // chain and the cell side by its buffer hint
                // ({@see mixedArrayRecurse}), so no inner repr is guessed.
                $other = $na === self::EK_ARRAY ? $nb : $na;
                return $other === self::EK_CELL || $other === self::EK_HINT;
            }
            if ($na !== self::EK_ARRAY) {
                return true;
            }
        }
        return true;
    }

    /**
     * `__mir_elem_to_cell(v, ek) -> i64` — lift a raw array element to a cell so
     * the tagged comparators can dispatch on it. EK_CELL is the identity; a raw
     * double's bits are re-boxed through box_float so a signaling NaN can't
     * collide with the tagged range (0xFFF1..0xFFF8).
     */
    /** `%<out> = <raw> as a cell`: by the chain, or by `%<arr>`'s buffer hint when
     *  the chain is {@see EK_HINT} or {@see EK_CELL} — a cell-typed channel may be
     *  backed by a raw-hinted buffer (docs/design/value-channels.md), so the hint,
     *  not the static type, says what the word is; a CELL-hinted buffer decodes to itself. */
    private static function elemToCellByChain(string $arr, string $raw, string $ek, string $out): string
    {
        return '  %' . $out . 'h6 = icmp eq i64 %' . $ek . ', ' . (string)self::EK_HINT . "\n"
            . '  %' . $out . 'h0 = icmp eq i64 %' . $ek . ', ' . (string)self::EK_CELL . "\n"
            . '  %' . $out . 'h = or i1 %' . $out . 'h6, %' . $out . "h0\n"
            . '  br i1 %' . $out . 'h, label %' . $out . 'dec, label %' . $out . "chn\n"
            . $out . "dec:\n"
            . '  %' . $out . 'd = call i64 @__mir_elem_decode(ptr %' . $arr . ', i64 %' . $raw . ")\n"
            . '  br label %' . $out . "j\n"
            . $out . "chn:\n"
            . '  %' . $out . 'c = call i64 @__mir_elem_to_cell(i64 %' . $raw . ', i64 %' . $ek . ")\n"
            . '  br label %' . $out . "j\n"
            . $out . "j:\n"
            . '  %' . $out . ' = phi i64 [ %' . $out . 'd, %' . $out . 'dec ], [ %' . $out . 'c, %' . $out . "chn ]\n";
    }

    /**
     * The element pair where ONE side is a RAW nested array (its chain nibble
     * {@see EK_ARRAY}) and the other a cell — an `array<string, mixed>` built
     * from json_decode() against the same literal. When the cell holds an
     * array too, both are compared one level down: the raw side by the rest of
     * its chain, the cell side by its buffer's hint ({@see EK_HINT}). Handing
     * the boxed raw array to the tagged comparator instead would read its raw
     * elements as cells. Expects `%va`/`%vb` (both sides as cells), `%aisarr`/
     * `%bisarr`, `%eka`/`%ekb`; branches to `mxgo` (with `%mxpa`/`%mxka`/
     * `%mxpb`/`%mxkb` live, the caller emits the recursive call there) or to
     * `tagcmp`, which the caller defines.
     */
    private static function mixedArrayRecurse(string $mask): string
    {
        $out  = "  %mxone = xor i1 %aisarr, %bisarr\n";
        $out .= "  %mxta = call i64 @__manticore_tag(i64 %va)\n";
        $out .= "  %mxtb = call i64 @__manticore_tag(i64 %vb)\n";
        $out .= "  %mxaa = icmp eq i64 %mxta, 7\n";
        $out .= "  %mxab = icmp eq i64 %mxtb, 7\n";
        $out .= "  %mxarr = and i1 %mxaa, %mxab\n";
        $out .= "  %mxgo0 = and i1 %mxone, %mxarr\n";
        $out .= "  br i1 %mxgo0, label %mxgo, label %tagcmp\n";
        $out .= "mxgo:\n";
        $out .= "  %mxia = and i64 %va, " . $mask . "\n";
        $out .= "  %mxpa = inttoptr i64 %mxia to ptr\n";
        $out .= "  %mxib = and i64 %vb, " . $mask . "\n";
        $out .= "  %mxpb = inttoptr i64 %mxib to ptr\n";
        $out .= "  %mxra = lshr i64 %eka, 4\n";
        $out .= "  %mxrb = lshr i64 %ekb, 4\n";
        $out .= "  %mxka = select i1 %aisarr, i64 %mxra, i64 " . (string)self::EK_HINT . "\n";
        $out .= "  %mxkb = select i1 %bisarr, i64 %mxrb, i64 " . (string)self::EK_HINT . "\n";
        return $out;
    }

    private function elemToCellRuntime(): string
    {
        $out  = "\ndefine i64 @__mir_elem_to_cell(i64 %v, i64 %ek) {\nentry:\n";
        $out .= "  %k = and i64 %ek, 15\n";
        $out .= "  switch i64 %k, label %cell [\n";
        $out .= "    i64 " . self::EK_INT    . ", label %asint\n";
        $out .= "    i64 " . self::EK_FLOAT  . ", label %asfloat\n";
        $out .= "    i64 " . self::EK_STRING . ", label %asstr\n";
        $out .= "    i64 " . self::EK_BOOL   . ", label %asbool\n";
        $out .= "    i64 " . self::EK_ARRAY  . ", label %asarr\n";
        $out .= "    i64 " . self::EK_OBJ    . ", label %asobj\n";
        $out .= "  ]\n";
        $out .= "cell:\n  ret i64 %v\n";
        $out .= "asarr:\n";
        $out .= "  %ap = inttoptr i64 %v to ptr\n";
        $out .= "  %ba = call i64 @__manticore_box_array(ptr %ap)\n  ret i64 %ba\n";
        $out .= "asobj:\n";
        $out .= "  %op = inttoptr i64 %v to ptr\n";
        $out .= "  %bo = call i64 @__manticore_box_object(ptr %op)\n  ret i64 %bo\n";
        $out .= "asint:\n";
        $out .= "  %bi = call i64 @__manticore_box_int(i64 %v)\n  ret i64 %bi\n";
        $out .= "asfloat:\n";
        $out .= \Compile\Mir\RuntimeLibrary::denormDecodeIr('%vdec', '%v', 'dn') . "  %fd = bitcast i64 %vdec to double\n";
        $out .= "  %bf = call i64 @__manticore_box_float(double %fd)\n  ret i64 %bf\n";
        $out .= "asstr:\n";
        $out .= "  %sp = inttoptr i64 %v to ptr\n";
        $out .= "  %bs = call i64 @__manticore_box_ptr(ptr %sp)\n  ret i64 %bs\n";
        $out .= "asbool:\n";
        $out .= "  %bb = call i64 @__manticore_box_bool(i64 %v)\n  ret i64 %bb\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * The array half of PHP's comparison table, over the unified array layout.
     *
     * `__mir_array_loose_eq(a, eka, b, ekb) -> i1` — PHP `==`: same count, and
     * every key of `a` present in `b` with a loosely-equal value. Key ORDER is
     * irrelevant (`['x'=>1,'y'=>2] == ['y'=>2,'x'=>1]`), so `b` is probed by key
     * rather than walked in step.
     *
     * `__mir_array_strict_eq(a, eka, b, ekb) -> i1` — PHP `===`: same count,
     * same key/value pairs in the SAME ORDER, compared strictly. Walks both in
     * step and compares key i against key i.
     *
     * `__mir_array_compare(a, eka, b, ekb) -> i64` — PHP `<`/`>`/`<=>`: fewer
     * members is smaller; at equal count the first key of `a` missing from `b`
     * makes them uncomparable (PHP answers 1), else the first non-zero element
     * comparison wins.
     *
     * All three recurse back into the tagged comparators for the elements, so a
     * nested `[[1,2],[3]]` compares by value at every level.
     */
    private function arrayCompareRuntime(): string
    {
        $mask = '281474976710655';
        $out  = $this->elemToCellRuntime();

        // Walk `a`, probing `b` by key. Shared by loose_eq (loose element
        // compare) and compare (ordering); $mode 'e' or 'c'.
        $walk = function (string $mode) use ($mask): string {
            $eq = $mode === 'e';
            $fn = $eq ? '__mir_array_loose_eq' : '__mir_array_compare';
            $ret = $eq ? 'i1' : 'i64';
            $no  = $eq ? 'ret i1 false' : 'ret i64 1';
            $out  = "\ndefine " . $ret . " @" . $fn . "(ptr %a, i64 %eka, ptr %b, i64 %ekb) {\nentry:\n";
            $out .= "  %anull = icmp eq ptr %a, null\n";
            $out .= "  %bnull = icmp eq ptr %b, null\n";
            $out .= "  %anynull = or i1 %anull, %bnull\n";
            $out .= "  br i1 %anynull, label %nulls, label %lens\n";
            $out .= "nulls:\n";
            $out .= "  %bothnull = and i1 %anull, %bnull\n";
            $out .= $eq
                ? "  ret i1 %bothnull\n"
                : "  %nres = select i1 %bothnull, i64 0, i64 1\n  ret i64 %nres\n";
            $out .= "lens:\n";
            // live_len compacts out tombstones so both the length comparison
            // and the element walk see live counts / no holes.
            $out .= "  %la = call i64 @__mir_array_live_len(ptr %a)\n";
            $out .= "  %lb = call i64 @__mir_array_live_len(ptr %b)\n";
            if ($eq) {
                $out .= "  %leneq = icmp eq i64 %la, %lb\n";
                $out .= "  br i1 %leneq, label %loop, label %no\n";
            } else {
                // PHP: the array with fewer members is the smaller one.
                $out .= "  %lenlt = icmp slt i64 %la, %lb\n";
                $out .= "  %lengt = icmp sgt i64 %la, %lb\n";
                $out .= "  %lendiff = or i1 %lenlt, %lengt\n";
                $out .= "  br i1 %lendiff, label %bylen, label %loop\n";
                $out .= "bylen:\n";
                $out .= "  %lres = select i1 %lenlt, i64 -1, i64 1\n  ret i64 %lres\n";
            }
            $out .= "loop:\n";
            $out .= "  %i = phi i64 [ 0, %lens ], [ %inext, %cont ]\n";
            $out .= "  %done = icmp sge i64 %i, %la\n";
            $out .= "  br i1 %done, label %yes, label %body\n";
            $out .= "body:\n";
            $out .= "  %k = call i64 @__mir_array_key_cell_at(ptr %a, i64 %i)\n";
            $out .= "  %rawa = call i64 @__mir_array_value_at(ptr %a, i64 %i)\n";
            $out .= "  %tk = call i64 @__manticore_tag(i64 %k)\n";
            $out .= "  %kisstr = icmp eq i64 %tk, 4\n";
            $out .= "  br i1 %kisstr, label %skey, label %ikey\n";
            $out .= "skey:\n";
            $out .= "  %kp = and i64 %k, " . $mask . "\n";
            $out .= "  %kpp = inttoptr i64 %kp to ptr\n";
            $out .= "  %hass = call i64 @__mir_array_isset_str(ptr %b, ptr %kpp, i64 0, i64 0)\n";
            $out .= "  %hassb = icmp ne i64 %hass, 0\n";
            $out .= "  br i1 %hassb, label %sget, label %no\n";
            $out .= "sget:\n";
            $out .= "  %rawb1 = call i64 @__mir_array_get_str(ptr %b, ptr %kpp, i64 0, i64 0)\n";
            $out .= "  br label %have\n";
            $out .= "ikey:\n";
            $out .= "  %ki = call i64 @__manticore_unbox_int(i64 %k)\n";
            $out .= "  %hasi = call i64 @__mir_array_isset_int(ptr %b, i64 %ki)\n";
            $out .= "  %hasib = icmp ne i64 %hasi, 0\n";
            $out .= "  br i1 %hasib, label %iget, label %no\n";
            $out .= "iget:\n";
            $out .= "  %rawb2 = call i64 @__mir_array_get_int(ptr %b, i64 %ki)\n";
            $out .= "  br label %have\n";
            // A RAW nested array on BOTH sides recurses one level down the chain
            // instead of going through the tagged comparator — box_array'ing it
            // would tell the tagged path the inner elements are cells, and they
            // are not. emitCmp's chainsComparable() rejects the mixed pairing,
            // so raw-vs-cell can't reach here.
            $out .= "have:\n";
            $out .= "  %rawb = phi i64 [ %rawb1, %sget ], [ %rawb2, %iget ]\n";
            $out .= "  %eka0 = and i64 %eka, 15\n";
            $out .= "  %ekb0 = and i64 %ekb, 15\n";
            $out .= "  %aisarr = icmp eq i64 %eka0, " . self::EK_ARRAY . "\n";
            $out .= "  %bisarr = icmp eq i64 %ekb0, " . self::EK_ARRAY . "\n";
            $out .= "  %bothrawarr = and i1 %aisarr, %bisarr\n";
            $out .= "  br i1 %bothrawarr, label %rec, label %viacell\n";
            $out .= "rec:\n";
            $out .= "  %reca = inttoptr i64 %rawa to ptr\n";
            $out .= "  %recb = inttoptr i64 %rawb to ptr\n";
            $out .= "  %eka1 = lshr i64 %eka, 4\n";
            $out .= "  %ekb1 = lshr i64 %ekb, 4\n";
            if ($eq) {
                $out .= "  %re = call i1 @" . $fn . "(ptr %reca, i64 %eka1, ptr %recb, i64 %ekb1)\n";
                $out .= "  br i1 %re, label %cont, label %no\n";
            } else {
                $out .= "  %rc = call i64 @" . $fn . "(ptr %reca, i64 %eka1, ptr %recb, i64 %ekb1)\n";
                $out .= "  %rcz = icmp eq i64 %rc, 0\n";
                $out .= "  br i1 %rcz, label %cont, label %recdiff\n";
                $out .= "recdiff:\n  ret i64 %rc\n";
            }
            $out .= "viacell:\n";
            $out .= self::elemToCellByChain('a', 'rawa', 'eka', 'va') . self::elemToCellByChain('b', 'rawb', 'ekb', 'vb');
            $out .= self::mixedArrayRecurse($mask);
            if ($eq) {
                $out .= "  %mxr = call i1 @" . $fn . "(ptr %mxpa, i64 %mxka, ptr %mxpb, i64 %mxkb)\n";
                $out .= "  br i1 %mxr, label %cont, label %no\n";
            } else {
                $out .= "  %mxr = call i64 @" . $fn . "(ptr %mxpa, i64 %mxka, ptr %mxpb, i64 %mxkb)\n";
                $out .= "  %mxz = icmp eq i64 %mxr, 0\n";
                $out .= "  br i1 %mxz, label %cont, label %mxdiff\n";
                $out .= "mxdiff:\n  ret i64 %mxr\n";
            }
            $out .= "tagcmp:\n";
            if ($eq) {
                $out .= "  %e = call i64 @__manticore_tagged_loose_eq(i64 %va, i64 %vb)\n";
                $out .= "  %eb = icmp ne i64 %e, 0\n";
                $out .= "  br i1 %eb, label %cont, label %no\n";
            } else {
                $out .= "  %c = call i64 @__manticore_tagged_compare(i64 %va, i64 %vb)\n";
                $out .= "  %cz = icmp eq i64 %c, 0\n";
                $out .= "  br i1 %cz, label %cont, label %diff\n";
                $out .= "diff:\n  ret i64 %c\n";
            }
            $out .= "cont:\n";
            $out .= "  %inext = add i64 %i, 1\n";
            $out .= "  br label %loop\n";
            $out .= $eq ? "yes:\n  ret i1 true\n" : "yes:\n  ret i64 0\n";
            $out .= "no:\n  " . $no . "\n";
            $out .= "}\n";
            return $out;
        };
        $out .= $walk('e');
        $out .= $walk('c');

        // `===`: same length, same key/value pairs in the same ORDER.
        $out .= "\ndefine i1 @__mir_array_strict_eq(ptr %a, i64 %eka, ptr %b, i64 %ekb) {\nentry:\n";
        $out .= "  %anull = icmp eq ptr %a, null\n";
        $out .= "  %bnull = icmp eq ptr %b, null\n";
        $out .= "  %anynull = or i1 %anull, %bnull\n";
        $out .= "  br i1 %anynull, label %nulls, label %lens\n";
        $out .= "nulls:\n";
        $out .= "  %bothnull = and i1 %anull, %bnull\n  ret i1 %bothnull\n";
        $out .= "lens:\n";
        $out .= "  %la = load i64, ptr %a\n";
        $out .= "  %lb = load i64, ptr %b\n";
        $out .= "  %leneq = icmp eq i64 %la, %lb\n";
        $out .= "  br i1 %leneq, label %loop, label %no\n";
        $out .= "loop:\n";
        $out .= "  %i = phi i64 [ 0, %lens ], [ %inext, %cont ]\n";
        $out .= "  %done = icmp sge i64 %i, %la\n";
        $out .= "  br i1 %done, label %yes, label %body\n";
        $out .= "body:\n";
        $out .= "  %ka = call i64 @__mir_array_key_cell_at(ptr %a, i64 %i)\n";
        $out .= "  %kb = call i64 @__mir_array_key_cell_at(ptr %b, i64 %i)\n";
        $out .= "  %keq = call i64 @__manticore_tagged_strict_eq(i64 %ka, i64 %kb)\n";
        $out .= "  %keqb = icmp ne i64 %keq, 0\n";
        $out .= "  br i1 %keqb, label %vals, label %no\n";
        $out .= "vals:\n";
        $out .= "  %rawa = call i64 @__mir_array_value_at(ptr %a, i64 %i)\n";
        $out .= "  %rawb = call i64 @__mir_array_value_at(ptr %b, i64 %i)\n";
        $out .= "  %eka0 = and i64 %eka, 15\n";
        $out .= "  %ekb0 = and i64 %ekb, 15\n";
        $out .= "  %aisarr = icmp eq i64 %eka0, " . self::EK_ARRAY . "\n";
        $out .= "  %bisarr = icmp eq i64 %ekb0, " . self::EK_ARRAY . "\n";
        $out .= "  %bothrawarr = and i1 %aisarr, %bisarr\n";
        $out .= "  br i1 %bothrawarr, label %rec, label %viacell\n";
        $out .= "rec:\n";
        $out .= "  %reca = inttoptr i64 %rawa to ptr\n";
        $out .= "  %recb = inttoptr i64 %rawb to ptr\n";
        $out .= "  %eka1 = lshr i64 %eka, 4\n";
        $out .= "  %ekb1 = lshr i64 %ekb, 4\n";
        $out .= "  %re = call i1 @__mir_array_strict_eq(ptr %reca, i64 %eka1, ptr %recb, i64 %ekb1)\n";
        $out .= "  br i1 %re, label %cont, label %no\n";
        $out .= "viacell:\n";
        $out .= self::elemToCellByChain('a', 'rawa', 'eka', 'va') . self::elemToCellByChain('b', 'rawb', 'ekb', 'vb');
        $out .= self::mixedArrayRecurse($mask);
        $out .= "  %mxr = call i1 @__mir_array_strict_eq(ptr %mxpa, i64 %mxka, ptr %mxpb, i64 %mxkb)\n";
        $out .= "  br i1 %mxr, label %cont, label %no\n";
        $out .= "tagcmp:\n";
        $out .= "  %veq = call i64 @__manticore_tagged_strict_eq(i64 %va, i64 %vb)\n";
        $out .= "  %veqb = icmp ne i64 %veq, 0\n";
        $out .= "  br i1 %veqb, label %cont, label %no\n";
        $out .= "cont:\n";
        $out .= "  %inext = add i64 %i, 1\n";
        $out .= "  br label %loop\n";
        $out .= "yes:\n  ret i1 true\n";
        $out .= "no:\n  ret i1 false\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * The shared head of PHP's comparison table, emitted into both
     * `tagged_loose_eq` ($mode 'e' → i64 0/1) and `tagged_compare` ($mode 'c'
     * → i64 -1/0/+1). Expects %ta/%tb (the operand tags) live, and falls
     * through to a `row4:` label the caller defines for the number/string row.
     * Row order is load-bearing and follows the PHP manual's table top-down:
     *   1. null <=> string   — NULL becomes "", compare as strings. MUST precede
     *      the bool row: `null == "0"` is FALSE ("" vs "0"), but the bool row
     *      would call both falsy and answer TRUE.
     *   2. bool|null <=> anything — both sides to bool, FALSE < TRUE.
     *   3. object <=> object, then object <=> anything (object is greater — this
     *      outranks the array row, so an object beats an array).
     *   4. array <=> array, then array <=> anything (array is greater).
     * Everything else falls through to row4 (numbers, strings, numeric strings).
     */
    private function juggleRows(string $mode): string
    {
        $eq = $mode === 'e';
        $mask = '281474976710655';
        // Row 1 — null <=> string.
        $out  = "  %r1a = icmp eq i64 %ta, 3\n";
        $out .= "  %r1b = icmp eq i64 %tb, 4\n";
        $out .= "  %r1ab = and i1 %r1a, %r1b\n";
        $out .= "  br i1 %r1ab, label %nullstrB, label %chk1b\n";
        $out .= "chk1b:\n";
        $out .= "  %r1c = icmp eq i64 %ta, 4\n";
        $out .= "  %r1d = icmp eq i64 %tb, 3\n";
        $out .= "  %r1cd = and i1 %r1c, %r1d\n";
        $out .= "  br i1 %r1cd, label %nullstrA, label %row2\n";
        $out .= "nullstrB:\n";
        $out .= "  %nsb = and i64 %b, $mask\n";
        $out .= "  %nsbp = inttoptr i64 %nsb to ptr\n";
        $out .= "  %nsbl = call i64 @__mir_strlen(ptr %nsbp)\n";
        $out .= "  %nsbz = icmp eq i64 %nsbl, 0\n";
        $out .= $eq
            ? "  %nsbr = zext i1 %nsbz to i64\n  ret i64 %nsbr\n"
            : "  %nsbr = select i1 %nsbz, i64 0, i64 -1\n  ret i64 %nsbr\n";
        $out .= "nullstrA:\n";
        $out .= "  %nsa = and i64 %a, $mask\n";
        $out .= "  %nsap = inttoptr i64 %nsa to ptr\n";
        $out .= "  %nsal = call i64 @__mir_strlen(ptr %nsap)\n";
        $out .= "  %nsaz = icmp eq i64 %nsal, 0\n";
        $out .= $eq
            ? "  %nsar = zext i1 %nsaz to i64\n  ret i64 %nsar\n"
            : "  %nsar = select i1 %nsaz, i64 0, i64 1\n  ret i64 %nsar\n";
        // Row 2 — bool|null <=> anything.
        $out .= "row2:\n";
        $out .= "  %r2a = icmp eq i64 %ta, 2\n";
        $out .= "  %r2b = icmp eq i64 %ta, 3\n";
        $out .= "  %r2c = icmp eq i64 %tb, 2\n";
        $out .= "  %r2d = icmp eq i64 %tb, 3\n";
        $out .= "  %r2ab = or i1 %r2a, %r2b\n";
        $out .= "  %r2cd = or i1 %r2c, %r2d\n";
        $out .= "  %r2any = or i1 %r2ab, %r2cd\n";
        $out .= "  br i1 %r2any, label %boolrow, label %rowobj\n";
        $out .= "boolrow:\n";
        $out .= "  %tva = call i64 @__manticore_tagged_truthy(i64 %a)\n";
        $out .= "  %tvb = call i64 @__manticore_tagged_truthy(i64 %b)\n";
        if ($eq) {
            $out .= "  %beq = icmp eq i64 %tva, %tvb\n";
            $out .= "  %bez = zext i1 %beq to i64\n  ret i64 %bez\n";
        } else {
            $out .= "  %blt = icmp slt i64 %tva, %tvb\n";
            $out .= "  %bgt = icmp sgt i64 %tva, %tvb\n";
            $out .= "  %bsel = select i1 %bgt, i64 1, i64 0\n";
            $out .= "  %bres = select i1 %blt, i64 -1, i64 %bsel\n  ret i64 %bres\n";
        }
        // Row 3 — objects. Ordered ABOVE the array row: PHP ranks an object
        // greater than everything, an array greater than everything else.
        $out .= "rowobj:\n";
        $out .= "  %aobj = icmp eq i64 %ta, 8\n";
        $out .= "  %bobj = icmp eq i64 %tb, 8\n";
        $out .= "  %bothobj = and i1 %aobj, %bobj\n";
        $out .= "  br i1 %bothobj, label %objboth, label %objmix\n";
        // Two objects: php's structural compare ({@see objCompareRuntime}) —
        // the same class compares its properties, a different class never
        // equals and orders as uncomparable.
        $out .= "objboth:\n";
        $out .= "  %oa = and i64 %a, $mask\n";
        $out .= "  %ob = and i64 %b, $mask\n";
        $out .= '  %oez = call i64 @__mir_obj_compare(i64 %oa, i64 %ob, i64 ' . ($eq ? '0' : '1') . ")\n";
        $out .= "  ret i64 %oez\n";
        $out .= "objmix:\n";
        $out .= "  %anyobj = or i1 %aobj, %bobj\n";
        $out .= "  br i1 %anyobj, label %objstr, label %rowarr\n";
        // An object against a string compares its __toString() (the program's
        // hook, null when no class declares one) with the string.
        $out .= "objstr:\n";
        $out .= "  %osta = icmp eq i64 %ta, 4\n";
        $out .= "  %ostb = icmp eq i64 %tb, 4\n";
        $out .= "  %os1 = and i1 %aobj, %ostb\n";
        $out .= "  %os2 = and i1 %bobj, %osta\n";
        $out .= "  %os = or i1 %os1, %os2\n";
        $out .= "  %osh = load ptr, ptr @__mir_obj_to_str_soft_hook\n";
        $out .= "  %osnn = icmp ne ptr %osh, null\n";
        $out .= "  %osok = and i1 %os, %osnn\n";
        $out .= "  br i1 %osok, label %osdo, label %objgreater\n";
        $out .= "osdo:\n";
        $out .= "  %osov = select i1 %os1, i64 %a, i64 %b\n";
        $out .= "  %ossv = select i1 %os1, i64 %b, i64 %a\n";
        $out .= "  %osostr = call ptr %osh(i64 %osov)\n";
        $out .= "  %osnul = icmp eq ptr %osostr, null\n";
        $out .= "  br i1 %osnul, label %objgreater, label %osdo2\n";
        $out .= "osdo2:\n";
        $out .= "  %osspi = and i64 %ossv, $mask\n";
        $out .= "  %ossp = inttoptr i64 %osspi to ptr\n";
        if ($eq) {
            $out .= "  %osle = call i1 @__mir_str_loose_eq(ptr %osostr, ptr %ossp)\n";
            $out .= "  %osres = zext i1 %osle to i64\n";
        } else {
            $out .= "  %osc = call i64 @__mir_str_cmp(ptr %osostr, ptr %ossp)\n";
            $out .= "  %osneg = sub i64 0, %osc\n";
            $out .= "  %osoc = select i1 %os1, i64 %osc, i64 %osneg\n";
            $out .= "  %oslt = icmp slt i64 %osoc, 0\n";
            $out .= "  %osgt = icmp sgt i64 %osoc, 0\n";
            $out .= "  %ossel = select i1 %osgt, i64 1, i64 0\n";
            $out .= "  %osres = select i1 %oslt, i64 -1, i64 %ossel\n";
        }
        $out .= "  call void @__mir_rc_release_s(ptr %osostr)\n";
        $out .= "  ret i64 %osres\n";
        $out .= "objgreater:\n";
        $out .= $eq
            ? "  ret i64 0\n"
            : "  %ogr = select i1 %aobj, i64 1, i64 -1\n  ret i64 %ogr\n";
        // Row 4 — arrays.
        $out .= "rowarr:\n";
        $out .= "  %aarr = icmp eq i64 %ta, 7\n";
        $out .= "  %barr = icmp eq i64 %tb, 7\n";
        $out .= "  %botharr = and i1 %aarr, %barr\n";
        $out .= "  br i1 %botharr, label %arrboth, label %arrmix\n";
        // Both operands arrive through a cell, so the "erased ⟹ cell" invariant
        // says their elements are boxed: element kind 0 on both sides.
        $out .= "arrboth:\n";
        $out .= "  %aap = and i64 %a, $mask\n";
        $out .= "  %aapp = inttoptr i64 %aap to ptr\n";
        $out .= "  %bap = and i64 %b, $mask\n";
        $out .= "  %bapp = inttoptr i64 %bap to ptr\n";
        if ($eq) {
            $out .= "  %are = call i1 @__mir_array_loose_eq(ptr %aapp, i64 6, ptr %bapp, i64 6)\n";
            $out .= "  %arez = zext i1 %are to i64\n  ret i64 %arez\n";
        } else {
            $out .= "  %arc = call i64 @__mir_array_compare(ptr %aapp, i64 6, ptr %bapp, i64 6)\n";
            $out .= "  ret i64 %arc\n";
        }
        $out .= "arrmix:\n";
        $out .= "  %anyarr = or i1 %aarr, %barr\n";
        $out .= "  br i1 %anyarr, label %arrgreater, label %row4\n";
        $out .= "arrgreater:\n";
        $out .= $eq
            ? "  ret i64 0\n"
            : "  %agr = select i1 %aarr, i64 1, i64 -1\n  ret i64 %agr\n";
        return $out;
    }

    private function taggedCompareRuntime(): string
    {
        $out  = "\ndefine i64 @__manticore_tagged_compare(i64 %a, i64 %b) {\n";
        // Two INLINE int cells compare their payloads directly — a loop bound
        // over erased values (`$i >= $index` in php-cs-fixer's insertSlices)
        // was 6% of the run in the general dispatch below.
        $ih = (string)((1 << 48) | \PHP_INT_MIN | 0x7FF0000000000000);
        $out .= "entry:\n";
        $out .= "  %qah = and i64 %a, -281474976710656\n";
        $out .= "  %qbh = and i64 %b, -281474976710656\n";
        $out .= "  %qai = icmp eq i64 %qah, " . $ih . "\n";
        $out .= "  %qbi = icmp eq i64 %qbh, " . $ih . "\n";
        $out .= "  %qii = and i1 %qai, %qbi\n";
        $out .= "  br i1 %qii, label %qfast, label %slow\n";
        $out .= "qfast:\n";
        $out .= "  %qas = shl i64 %a, 16\n  %qa = ashr i64 %qas, 16\n";
        $out .= "  %qbs = shl i64 %b, 16\n  %qb = ashr i64 %qbs, 16\n";
        $out .= "  %qlt = icmp slt i64 %qa, %qb\n  %qgt = icmp sgt i64 %qa, %qb\n";
        $out .= "  %qsel = select i1 %qgt, i64 1, i64 0\n  %qres = select i1 %qlt, i64 -1, i64 %qsel\n  ret i64 %qres\n";
        $out .= "slow:\n";
        $out .= "  %ta = call i64 @__manticore_tag(i64 %a)\n";
        $out .= "  %tb = call i64 @__manticore_tag(i64 %b)\n";
        $out .= $this->juggleRows('c');
        $out .= "row4:\n";
        $out .= "  %as = icmp eq i64 %ta, 4\n";
        $out .= "  %bs = icmp eq i64 %tb, 4\n";
        $out .= "  %bothstr = and i1 %as, %bs\n";
        $out .= "  br i1 %bothstr, label %chknum, label %chkint\n";
        // Two strings: PHP compares them NUMERICALLY when both are numeric
        // ("10" > "9"), byte-wise otherwise ("abc" < "abd").
        $out .= "chknum:\n";
        $out .= "  %anum = call i1 @__mir_cell_numeric(i64 %a)\n";
        $out .= "  %bnum = call i1 @__mir_cell_numeric(i64 %b)\n";
        $out .= "  %bothnum = and i1 %anum, %bnum\n";
        $out .= "  br i1 %bothnum, label %nstr, label %strcmp\n";
        $out .= "nstr:\n";
        $out .= "  %npa = and i64 %a, 281474976710655\n  %nppa = inttoptr i64 %npa to ptr\n";
        $out .= "  %npb = and i64 %b, 281474976710655\n  %nppb = inttoptr i64 %npb to ptr\n";
        $out .= "  %nc = call i64 @__mir_num_str_cmp(ptr %nppa, ptr %nppb)\n  ret i64 %nc\n";
        $out .= "strcmp:\n";
        $out .= "  %ppa = call ptr @__manticore_tagged_to_str(i64 %a)\n";
        $out .= "  %ppb = call ptr @__manticore_tagged_to_str(i64 %b)\n";
        $out .= "  %sc = call i64 @__mir_str_cmp(ptr %ppa, ptr %ppb)\n";
        // tagged_to_str hands back a string cell's own payload (a borrow) and a
        // FRESH buffer for anything else — the number side of `5 < "abc"`, once
        // per comparison, i.e. per sort step. Release what it made.
        $out .= "  %pla = and i64 %a, 281474976710655\n  %plap = inttoptr i64 %pla to ptr\n";
        $out .= "  %fra = icmp ne ptr %ppa, %plap\n  br i1 %fra, label %rela, label %chkrelb\n";
        $out .= "rela:\n  call void @__mir_rc_release_s(ptr %ppa)\n  br label %chkrelb\n";
        $out .= "chkrelb:\n  %plb = and i64 %b, 281474976710655\n  %plbp = inttoptr i64 %plb to ptr\n";
        $out .= "  %frb = icmp ne ptr %ppb, %plbp\n  br i1 %frb, label %relb, label %scdone\n";
        $out .= "relb:\n  call void @__mir_rc_release_s(ptr %ppb)\n  br label %scdone\n";
        $out .= "scdone:\n";
        // str_cmp hands back the raw byte difference; this function's contract is
        // -1/0/+1 (a `<=>` result is returned verbatim now, not merely tested
        // against 0), so normalize the sign.
        $out .= "  %sclt = icmp slt i64 %sc, 0\n";
        $out .= "  %scgt = icmp sgt i64 %sc, 0\n";
        $out .= "  %scsel = select i1 %scgt, i64 1, i64 0\n";
        $out .= "  %scres = select i1 %sclt, i64 -1, i64 %scsel\n";
        $out .= "  ret i64 %scres\n";
        $out .= "chkint:\n";
        $out .= "  %ai = icmp eq i64 %ta, 1\n";
        $out .= "  %bi = icmp eq i64 %tb, 1\n";
        $out .= "  %bothint = and i1 %ai, %bi\n";
        $out .= "  br i1 %bothint, label %icmp, label %chkmix\n";
        // Exactly one side is a string, and (having missed %chknum) at least one
        // of the pair is NOT numeric: PHP casts the NUMBER to a string and
        // compares as strings, so `5 < "abc"` is true ('5' < 'a') and
        // `"abc" <=> 99999999999` is 1. Comparing the raw carriers instead only
        // agreed by accident — a string pointer happens to outrank a small int.
        $out .= "chkmix:\n";
        $out .= "  %anystr = or i1 %as, %bs\n";
        $out .= "  br i1 %anystr, label %mixnum, label %fcmp\n";
        // …unless that string IS numeric: php 8 compares a number with a
        // numeric string numerically (`10 < "9"` is false), and only a
        // non-numeric one as strings.
        $out .= "mixnum:\n";
        $out .= "  %msv = select i1 %as, i64 %a, i64 %b\n";
        $out .= "  %msn = call i1 @__mir_cell_numeric(i64 %msv)\n";
        $out .= "  br i1 %msn, label %fcmp, label %mixnan\n";
        // A NAN against a non-numeric string is uncomparable in BOTH orders
        // (zend_compare's DOUBLE/STRING arms answer 1 before any strcmp).
        $out .= "mixnan:\n";
        $out .= "  %mov = select i1 %as, i64 %b, i64 %a\n";
        $out .= "  %mod = call double @__manticore_tagged_to_double(i64 %mov)\n";
        $out .= "  %monan = fcmp uno double %mod, %mod\n";
        $out .= "  br i1 %monan, label %mixun, label %strcmp\n";
        $out .= "mixun:\n  ret i64 1\n";
        $out .= "icmp:\n";
        $out .= "  %ua = call i64 @__manticore_unbox_int(i64 %a)\n";
        $out .= "  %ub = call i64 @__manticore_unbox_int(i64 %b)\n";
        $out .= "  %ilt = icmp slt i64 %ua, %ub\n";
        $out .= "  %igt = icmp sgt i64 %ua, %ub\n";
        $out .= "  %isel = select i1 %igt, i64 1, i64 0\n";
        $out .= "  %ires = select i1 %ilt, i64 -1, i64 %isel\n";
        $out .= "  ret i64 %ires\n";
        $out .= "fcmp:\n";
        $out .= "  %da = call double @__manticore_tagged_to_double(i64 %a)\n";
        $out .= "  %db = call double @__manticore_tagged_to_double(i64 %b)\n";
        // ZEND_THREEWAY_COMPARE: equal 0, less -1, anything else — a NAN on
        // either side — 1 (uncomparable), not the 0 that made NAN "equal".
        $out .= "  %flt = fcmp olt double %da, %db\n";
        $out .= "  %feq = fcmp oeq double %da, %db\n";
        $out .= "  %fsel = select i1 %feq, i64 0, i64 1\n";
        $out .= "  %fres = select i1 %flt, i64 -1, i64 %fsel\n";
        $out .= "  ret i64 %fres\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * `==` / `===` for two NaN-boxed cells with PHP juggling. `__manticore_tagged_
     * loose_eq`: numbers, bools, null and NUMERIC strings compare numerically
     * (`5 == "5"`, `"10" == "1e1"`, `null == 0`); two strings where at least one is
     * non-numeric compare byte-wise; anything else falls back to raw-bit identity.
     * `__manticore_tagged_strict_eq`: different tag ⇒ not equal; strings compare
     * byte-wise (non-interned), everything else by raw bits. `__mir_is_numeric_str`
     * is the PHP-numeric-string test (strtod consumed the whole string modulo
     * trailing ASCII whitespace). Used by the cell==cell / cell===cell path.
     */
    /**
     * `__mir_obj_compare(a, b, mode) -> i64` — php's `==` (mode 0: 1/0) and
     * `<=>` (mode 1: -1/0/1) on two RAW object pointers (either may be null).
     *
     * The same instance is equal. Anything that is not an rc'd class instance
     * — an enum case singleton (ENUM_TAG_MAGIC), a closure env — compares by
     * identity alone, and two distinct ones are UNCOMPARABLE (1), as php's
     * enum and closure handlers answer — except two FAKE closures of one
     * function and receiver, which are equal. Two instances compare their COMPARE
     * VIEWS ({@see \Compile\MemoryAbi::DESCRIPTOR_CMP_VIEW_FN_OFFSET}) when
     * their compare GROUPS agree (the same class, or two `#[CompareKey]`
     * classes), else they are uncomparable. Everything is read through the
     * descriptor, so this body is a pure function and coalesces as
     * `linkonce_odr`.
     *
     * Recursion is php's protection flag: the objects on the left of every
     * compare in flight sit on a stack of frames (`{obj, prev}`, allocas
     * linked from `@__mir_obj_cmp_top`), and meeting one again throws
     * "Nesting level too deep - recursive dependency?". No depth limit — a
     * long chain that is not a cycle compares all the way down.
     */
    private function objCompareRuntime(): string
    {
        $pf = (string)\Compile\MemoryAbi::DESCRIPTOR_CMP_VIEW_FN_OFFSET;
        $gf = (string)\Compile\MemoryAbi::DESCRIPTOR_CMP_GROUP_OFFSET;
        $rcMagic = (string)\Compile\MemoryAbi::RC_TAG_MAGIC;
        $out  = "\n@__mir_obj_cmp_top = linkonce_odr global ptr null\n";
        $out .= "define i64 @__mir_obj_compare(i64 %a, i64 %b, i64 %mode) {\nentry:\n";
        $out .= "  %iseq = icmp eq i64 %mode, 0\n";
        $out .= "  %same = icmp eq i64 %a, %b\n";
        $out .= "  br i1 %same, label %equal, label %nulls\n";
        $out .= "nulls:\n";
        $out .= "  %az = icmp ult i64 %a, 65536\n  %bz = icmp ult i64 %b, 65536\n  %anyz = or i1 %az, %bz\n";
        $out .= "  br i1 %anyz, label %differ, label %magic\n";
        $out .= "magic:\n";
        $out .= "  %pa = inttoptr i64 %a to ptr\n  %pb = inttoptr i64 %b to ptr\n";
        $out .= "  %mpa = getelementptr inbounds i8, ptr %pa, i64 -8\n  %ma = load i64, ptr %mpa\n";
        $out .= "  %mpb = getelementptr inbounds i8, ptr %pb, i64 -8\n  %mb = load i64, ptr %mpb\n";
        $out .= "  %oka = icmp eq i64 %ma, $rcMagic\n  %okb = icmp eq i64 %mb, $rcMagic\n";
        $out .= "  %okab = and i1 %oka, %okb\n";
        $out .= "  br i1 %okab, label %descs, label %clo\n";
        // Two closure envs: php's FAKE closures (first-class callable /
        // Closure::fromCallable) are equal when they forward to the same
        // function — the identity hash their prefix carries
        // ({@see EmitLlvmCalls::closureMetaPrefix}) — and capture the same
        // receiver (`$this` or the bound object): the same shape word, then the
        // same capture payloads (a raw object and its boxed cell agree). Any
        // other pair of distinct closures differs.
        // `-32` is read only when `-8` holds no 0x7E66 magic (the instanceof
        // Closure probe, {@see emitClosureTest}).
        $hiMagic = (string)(\Compile\MemoryAbi::CLOSURE_TAG_MAGIC >> 48);
        $hOff = (string)\Compile\MemoryAbi::STRING_HASH_OFFSET;
        $cMask = (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK;
        $cMagic = (string)\Compile\MemoryAbi::CLOSURE_TAG_MAGIC;
        $out .= "clo:\n";
        $out .= "  %ha = lshr i64 %ma, 48\n  %hb = lshr i64 %mb, 48\n";
        $out .= "  %hma = icmp eq i64 %ha, $hiMagic\n  %hmb = icmp eq i64 %hb, $hiMagic\n  %hm = or i1 %hma, %hmb\n";
        $out .= "  br i1 %hm, label %differ, label %cenv\n";
        $out .= "cenv:\n";
        $out .= "  %cpa = getelementptr inbounds i8, ptr %pa, i64 $hOff\n  %ca = load i64, ptr %cpa\n";
        $out .= "  %cpb = getelementptr inbounds i8, ptr %pb, i64 $hOff\n  %cb = load i64, ptr %cpb\n";
        $out .= "  %cam = and i64 %ca, $cMask\n  %isca = icmp eq i64 %cam, $cMagic\n";
        $out .= "  %sameshape = icmp eq i64 %ca, %cb\n  %cok = and i1 %isca, %sameshape\n";
        $out .= "  br i1 %cok, label %cfcc, label %differ\n";
        $out .= "cfcc:\n";
        $out .= "  %cfa = load i64, ptr %pa\n  %cfb = load i64, ptr %pb\n";
        $out .= "  %tga = sub i64 %cfa, 24\n  %tgap = inttoptr i64 %tga to ptr\n  %tgva = load i64, ptr %tgap\n";
        $out .= "  %tgb = sub i64 %cfb, 24\n  %tgbp = inttoptr i64 %tgb to ptr\n  %tgvb = load i64, ptr %tgbp\n";
        $fccTag = (string)(self::CLOSURE_META_MAGIC | self::CLOSURE_META_FCC);
        $fccMask = (string)(-65536 | self::CLOSURE_META_FCC);
        $out .= "  %tma = and i64 %tgva, $fccMask\n  %tmb = and i64 %tgvb, $fccMask\n";
        $out .= "  %fa1 = icmp eq i64 %tma, $fccTag\n  %fb1 = icmp eq i64 %tmb, $fccTag\n  %fab = and i1 %fa1, %fb1\n";
        $out .= "  br i1 %fab, label %cid, label %differ\n";
        $out .= "cid:\n";
        $out .= "  %ida = sub i64 %cfa, 48\n  %idap = inttoptr i64 %ida to ptr\n  %idva = load i64, ptr %idap\n";
        $out .= "  %idb = sub i64 %cfb, 48\n  %idbp = inttoptr i64 %idb to ptr\n  %idvb = load i64, ptr %idbp\n";
        $out .= "  %sameid = icmp eq i64 %idva, %idvb\n";
        $out .= "  %csh = lshr i64 %ca, " . (string)\Compile\MemoryAbi::CLOSURE_SHAPE_SHIFT . "\n";
        $out .= "  %csl = and i64 %csh, 65535\n  %nslots = lshr i64 %csl, 1\n";
        $out .= "  br i1 %sameid, label %cloop, label %differ\n";
        $out .= "cloop:\n";
        $out .= "  %ci = phi i64 [ 1, %cid ], [ %ci1, %cnext ]\n";
        $out .= "  %clend = icmp uge i64 %ci, %nslots\n";
        $out .= "  br i1 %clend, label %equal, label %cslot\n";
        $out .= "cslot:\n";
        $out .= "  %spa = getelementptr inbounds i64, ptr %pa, i64 %ci\n  %sva = load i64, ptr %spa\n";
        $out .= "  %spb = getelementptr inbounds i64, ptr %pb, i64 %ci\n  %svb = load i64, ptr %spb\n";
        $out .= "  %sma = and i64 %sva, 281474976710655\n  %smb = and i64 %svb, 281474976710655\n  %ssame = icmp eq i64 %sma, %smb\n";
        $out .= "  br i1 %ssame, label %cnext, label %differ\n";
        $out .= "cnext:\n  %ci1 = add i64 %ci, 1\n  br label %cloop\n";
        $out .= "descs:\n";
        $out .= "  %da = load ptr, ptr %pa\n  %db = load ptr, ptr %pb\n";
        $out .= "  %dan = icmp eq ptr %da, null\n  %dbn = icmp eq ptr %db, null\n  %dnn = or i1 %dan, %dbn\n";
        $out .= "  br i1 %dnn, label %differ, label %groups\n";
        $out .= "groups:\n";
        $out .= "  %gpa = getelementptr inbounds i8, ptr %da, i64 $gf\n  %ga = load i64, ptr %gpa\n";
        $out .= "  %gpb = getelementptr inbounds i8, ptr %db, i64 $gf\n  %gb = load i64, ptr %gpb\n";
        $out .= "  %sameg = icmp eq i64 %ga, %gb\n  %gz = icmp eq i64 %ga, 0\n";
        $out .= "  %ngz = xor i1 %gz, true\n  %gok = and i1 %sameg, %ngz\n";
        $out .= "  br i1 %gok, label %views, label %differ\n";
        $out .= "views:\n";
        $out .= "  %fpa = getelementptr inbounds i8, ptr %da, i64 $pf\n  %fa = load ptr, ptr %fpa\n";
        $out .= "  %fpb = getelementptr inbounds i8, ptr %db, i64 $pf\n  %fb = load ptr, ptr %fpb\n";
        $out .= "  %fan = icmp eq ptr %fa, null\n  %fbn = icmp eq ptr %fb, null\n";
        $out .= "  %fboth = and i1 %fan, %fbn\n";
        $out .= "  br i1 %fboth, label %equal, label %fone\n";
        $out .= "fone:\n";
        $out .= "  %fany = or i1 %fan, %fbn\n";
        $out .= "  br i1 %fany, label %differ, label %scan\n";
        // Recursion: is `a` already on the left of a compare in flight?
        $out .= "scan:\n";
        $out .= "  %top = load ptr, ptr @__mir_obj_cmp_top\n  br label %sloop\n";
        $out .= "sloop:\n";
        $out .= "  %cur = phi ptr [ %top, %scan ], [ %nxt, %snext ]\n";
        $out .= "  %cend = icmp eq ptr %cur, null\n";
        $out .= "  br i1 %cend, label %walk, label %sbody\n";
        $out .= "sbody:\n";
        $out .= "  %co = load ptr, ptr %cur\n  %hit = icmp eq ptr %co, %pa\n";
        $out .= "  br i1 %hit, label %recur, label %snext\n";
        $out .= "snext:\n";
        $out .= "  %np = getelementptr inbounds i8, ptr %cur, i64 8\n  %nxt = load ptr, ptr %np\n";
        $out .= "  br label %sloop\n";
        $out .= "recur:\n";
        // The throw unwinds every compare in flight: none of them catches.
        $out .= "  store ptr null, ptr @__mir_obj_cmp_top\n";
        $out .= "  call i64 @manticore___mir_obj_cmp_recursion()\n";
        $out .= "  br label %differ\n";
        $out .= "walk:\n";
        $out .= "  %fr = alloca [2 x ptr]\n";
        $out .= "  store ptr %pa, ptr %fr\n";
        $out .= "  %frp = getelementptr inbounds i8, ptr %fr, i64 8\n  store ptr %top, ptr %frp\n";
        $out .= "  store ptr %fr, ptr @__mir_obj_cmp_top\n";
        $out .= "  %xa = call i64 %fa(ptr %pa)\n  %xb = call i64 %fb(ptr %pb)\n";
        $out .= "  %xap = inttoptr i64 %xa to ptr\n  %xbp = inttoptr i64 %xb to ptr\n";
        $out .= "  br i1 %iseq, label %weq, label %wcmp\n";
        $out .= "weq:\n";
        $out .= "  %le = call i1 @__mir_array_loose_eq(ptr %xap, i64 0, ptr %xbp, i64 0)\n";
        $out .= "  %lez = zext i1 %le to i64\n  br label %done\n";
        $out .= "wcmp:\n";
        $out .= "  %lc = call i64 @__mir_array_compare(ptr %xap, i64 0, ptr %xbp, i64 0)\n  br label %done\n";
        $out .= "done:\n";
        $out .= "  %r = phi i64 [ %lez, %weq ], [ %lc, %wcmp ]\n";
        $out .= "  store ptr %top, ptr @__mir_obj_cmp_top\n";
        $out .= "  call void @__mir_array_release_cell(ptr %xap)\n";
        $out .= "  call void @__mir_array_release_cell(ptr %xbp)\n";
        $out .= "  ret i64 %r\n";
        $out .= "equal:\n";
        $out .= "  %er = select i1 %iseq, i64 1, i64 0\n  ret i64 %er\n";
        $out .= "differ:\n";
        $out .= "  %dr = select i1 %iseq, i64 0, i64 1\n  ret i64 %dr\n}\n";
        return $out;
    }

    /**
     * `__mir_num_str_cmp(a, b) -> i64` (-1/0/1): php's `<=>` on two strings already
     * known to be NUMERIC (`zendi_smart_str_compare`). Two that fit an int compare as
     * ints, since a double of each rounds past 2^53. An int against an integer past
     * int64 is decided by that one's sign. Anything else compares as doubles, and where
     * those are equal though the values may not be, two integers past int64 on the same
     * side or two of the same infinity, as BYTES.
     *
     * `__mir_num_str_int(s, lv) -> i64` reads one: 0 = an int, stored in `lv`; 1 / -1 =
     * an integer above / below int64; 2 = a float. php's `_is_numeric_string_ex` stops
     * reading at 20 digits, so a number that long is an integer past int64 even with a
     * fraction behind it.
     */
    private function numericStrCompareRuntime(): string
    {
        $out  = '
define i64 @__mir_num_str_int(ptr %s, ptr %lv) {
entry:
  br label %ws
ws:
  %p = phi ptr [ %s, %entry ], [ %p1, %wsn ]
  %c = load i8, ptr %p
  %w0 = icmp eq i8 %c, 32
  %w1 = sub i8 %c, 9
  %w2 = icmp ult i8 %w1, 5
  %isw = or i1 %w0, %w2
  br i1 %isw, label %wsn, label %sgn
wsn:
  %p1 = getelementptr inbounds i8, ptr %p, i64 1
  br label %ws
sgn:
  %neg = icmp eq i8 %c, 45
  %pos = icmp eq i8 %c, 43
  %sg = or i1 %neg, %pos
  %p2 = getelementptr inbounds i8, ptr %p, i64 1
  %q = select i1 %sg, ptr %p2, ptr %p
  br label %zeros
zeros:
  %z = phi ptr [ %q, %sgn ], [ %z1, %zn ]
  %zc = load i8, ptr %z
  %isz = icmp eq i8 %zc, 48
  br i1 %isz, label %zn, label %digs
zn:
  %z1 = getelementptr inbounds i8, ptr %z, i64 1
  br label %zeros
digs:
  %d = phi ptr [ %z, %zeros ], [ %d1, %more ]
  %n = phi i64 [ 0, %zeros ], [ %n1, %more ]
  %v = phi i64 [ 0, %zeros ], [ %v1, %more ]
  %dc = load i8, ptr %d
  %dv = sub i8 %dc, 48
  %isd = icmp ult i8 %dv, 10
  br i1 %isd, label %more, label %stop
more:
  %d1 = getelementptr inbounds i8, ptr %d, i64 1
  %n1 = add i64 %n, 1
  %v10 = mul i64 %v, 10
  %dx = zext i8 %dv to i64
  %v1 = add i64 %v10, %dx
  %long = icmp uge i64 %n1, 20
  br i1 %long, label %over, label %digs
stop:
  %dot = icmp eq i8 %dc, 46
  %lc = or i8 %dc, 32
  %exp = icmp eq i8 %lc, 101
  %fl = or i1 %dot, %exp
  br i1 %fl, label %float, label %len
len:
  %n19 = icmp eq i64 %n, 19
  %top = icmp slt i64 %v, 0
  %edge = and i1 %n19, %top
  br i1 %edge, label %min, label %int
min:
  %ismin = icmp eq i64 %v, -9223372036854775808
  %end = icmp eq i8 %dc, 0
  %m1 = and i1 %ismin, %neg
  %m2 = and i1 %m1, %end
  br i1 %m2, label %int, label %over
int:
  %nv = sub i64 0, %v
  %iv = select i1 %neg, i64 %nv, i64 %v
  store i64 %iv, ptr %lv
  ret i64 0
over:
  %ov = select i1 %neg, i64 -1, i64 1
  ret i64 %ov
float:
  ret i64 2
}
';
        $out .= '
define i64 @__mir_num_str_cmp(ptr %a, ptr %b) {
entry:
  %la = alloca i64
  %lb = alloca i64
  %ka = call i64 @__mir_num_str_int(ptr %a, ptr %la)
  %kb = call i64 @__mir_num_str_int(ptr %b, ptr %lb)
  %ia = icmp eq i64 %ka, 0
  %ib = icmp eq i64 %kb, 0
  %ii = and i1 %ia, %ib
  br i1 %ii, label %ints, label %past
ints:
  %va = load i64, ptr %la
  %vb = load i64, ptr %lb
  %ilt = icmp slt i64 %va, %vb
  %igt = icmp sgt i64 %va, %vb
  %isel = zext i1 %igt to i64
  %ires = select i1 %ilt, i64 -1, i64 %isel
  ret i64 %ires
past:
  %fa = icmp eq i64 %ka, 2
  %fb = icmp eq i64 %kb, 2
  %anyf = or i1 %fa, %fb
  br i1 %anyf, label %dbl, label %side
side:
  %same = icmp eq i64 %ka, %kb
  br i1 %same, label %dbl, label %sign
sign:
  %sr = select i1 %ia, i64 %kb, i64 %ka
  %sn = sub i64 0, %sr
  %sres = select i1 %ia, i64 %sn, i64 %sr
  ret i64 %sres
dbl:
  %da = call double @__mir_php_strtod(ptr %a, ptr null)
  %db = call double @__mir_php_strtod(ptr %b, ptr null)
  %deq = fcmp oeq double %da, %db
  br i1 %deq, label %deqs, label %dne
dne:
  %dlt = fcmp olt double %da, %db
  %dres = select i1 %dlt, i64 -1, i64 1
  ret i64 %dres
deqs:
  %pinf = fcmp oeq double %da, 0x7FF0000000000000
  %ninf = fcmp oeq double %da, 0xFFF0000000000000
  %inf = or i1 %pinf, %ninf
  %inexact = xor i1 %anyf, true
  %tie = or i1 %inf, %inexact
  br i1 %tie, label %bytes, label %equal
equal:
  ret i64 0
bytes:
  %c = call i64 @__mir_str_cmp(ptr %a, ptr %b)
  %clt = icmp slt i64 %c, 0
  %cgt = icmp sgt i64 %c, 0
  %csel = zext i1 %cgt to i64
  %cres = select i1 %clt, i64 -1, i64 %csel
  ret i64 %cres
}
';
        return $out;
    }

    private function taggedEqRuntime(): string
    {
        $this->rt->needsStrcmp = true;
        $this->libcExtra['strtod'] = \Compile\Mir\RuntimeLibrary::strtodDecl();
        $out0 = $this->objCompareRuntime();
        // __mir_is_numeric_str(s) -> i1
        $out  = $out0 . "\ndefine i1 @__mir_is_numeric_str(ptr %s) {\nentry:\n";
        // A null carrier is `is_numeric(null)` — false, not a fault.
        $out .= "  %nul = icmp eq ptr %s, null\n";
        $out .= "  br i1 %nul, label %no, label %read\n";
        $out .= "read:\n";
        $out .= "  %c0 = load i8, ptr %s\n";
        $out .= "  %empty = icmp eq i8 %c0, 0\n";
        $out .= "  br i1 %empty, label %no, label %parse\n";
        $out .= "parse:\n";
        $out .= "  %end = alloca ptr\n";
        $out .= "  %d = call double @__mir_php_strtod(ptr %s, ptr %end)\n";
        $out .= "  %ep = load ptr, ptr %end\n";
        $out .= "  %noparse = icmp eq ptr %ep, %s\n";
        $out .= "  br i1 %noparse, label %no, label %tail\n";
        $out .= "tail:\n";
        $out .= "  %cur = phi ptr [ %ep, %parse ], [ %nxt, %skip ]\n";
        $out .= "  %tc = load i8, ptr %cur\n";
        $out .= "  %isnul = icmp eq i8 %tc, 0\n";
        $out .= "  br i1 %isnul, label %yes, label %chkws\n";
        $out .= "chkws:\n";
        // ASCII whitespace: space(32) tab(9) nl(10) cr(13) vt(11) ff(12)
        $out .= "  %w1 = icmp eq i8 %tc, 32\n  %w2 = icmp eq i8 %tc, 9\n";
        $out .= "  %w3 = icmp eq i8 %tc, 10\n  %w4 = icmp eq i8 %tc, 13\n";
        $out .= "  %w5 = icmp eq i8 %tc, 11\n  %w6 = icmp eq i8 %tc, 12\n";
        $out .= "  %o1 = or i1 %w1, %w2\n  %o2 = or i1 %w3, %w4\n  %o3 = or i1 %w5, %w6\n";
        $out .= "  %o4 = or i1 %o1, %o2\n  %isws = or i1 %o4, %o3\n";
        $out .= "  br i1 %isws, label %skip, label %no\n";
        $out .= "skip:\n  %nxt = getelementptr inbounds i8, ptr %cur, i64 1\n  br label %tail\n";
        $out .= "yes:\n  ret i1 true\n";
        $out .= "no:\n  ret i1 false\n}\n";

        $out .= $this->numericStrCompareRuntime();

        // isNumericCell(v) -> i1 : tag int/bool/null/float, OR a numeric string.
        $out .= "define i1 @__mir_cell_numeric(i64 %v) {\nentry:\n";
        $out .= "  %t = call i64 @__manticore_tag(i64 %v)\n";
        $out .= "  %t1 = icmp eq i64 %t, 1\n  %t2 = icmp eq i64 %t, 2\n";
        $out .= "  %t3 = icmp eq i64 %t, 3\n  %t6 = icmp eq i64 %t, 6\n";
        $out .= "  %n1 = or i1 %t1, %t2\n  %n2 = or i1 %t3, %t6\n  %numty = or i1 %n1, %n2\n";
        $out .= "  br i1 %numty, label %y, label %chkstr\n";
        $out .= "chkstr:\n";
        $out .= "  %isstr = icmp eq i64 %t, 4\n";
        $out .= "  br i1 %isstr, label %s, label %n\n";
        $out .= "s:\n  %p = and i64 %v, 281474976710655\n  %pp = inttoptr i64 %p to ptr\n";
        $out .= "  %sn = call i1 @__mir_is_numeric_str(ptr %pp)\n  ret i1 %sn\n";
        $out .= "y:\n  ret i1 true\n  n:\n  ret i1 false\n}\n";

        // __mir_inf_str_eq(d, s) -> i1: a float against a NON-numeric string is
        // compared as strings (php 8), and the only floats whose string form is
        // not numeric are the infinities — `INF == "INF"` is true.
        $out .= "@.mir.inf = private unnamed_addr constant [4 x i8] c\"INF\\00\"\n";
        $out .= "@.mir.ninf = private unnamed_addr constant [5 x i8] c\"-INF\\00\"\n";
        $out .= "define i1 @__mir_inf_str_eq(double %d, ptr %s) {\nentry:\n";
        $out .= "  %pi = fcmp oeq double %d, 0x7FF0000000000000\n  %ni = fcmp oeq double %d, 0xFFF0000000000000\n";
        $out .= "  %inf = or i1 %pi, %ni\n  br i1 %inf, label %cmp, label %no\n";
        $out .= "cmp:\n  %w = select i1 %pi, ptr @.mir.inf, ptr @.mir.ninf\n";
        $out .= "  %c = call i32 @strcmp(ptr %s, ptr %w)\n  %e = icmp eq i32 %c, 0\n  ret i1 %e\n";
        $out .= "no:\n  ret i1 false\n}\n";

        // __manticore_tagged_loose_eq(a,b) -> i64 (0/1)
        $out .= "define i64 @__manticore_tagged_loose_eq(i64 %a, i64 %b) {\nentry:\n";
        $out .= "  %ta = call i64 @__manticore_tag(i64 %a)\n";
        $out .= "  %tb = call i64 @__manticore_tag(i64 %b)\n";
        $out .= $this->juggleRows('e');
        $out .= "row4:\n";
        $out .= "  %an = call i1 @__mir_cell_numeric(i64 %a)\n";
        $out .= "  %bn = call i1 @__mir_cell_numeric(i64 %b)\n";
        $out .= "  %bothnum = and i1 %an, %bn\n";
        $out .= "  br i1 %bothnum, label %chknstr, label %chkstr\n";
        // Two numeric strings: exact, where a double of each would round.
        $out .= "chknstr:\n";
        $out .= "  %nsa4 = icmp eq i64 %ta, 4\n  %nsb4 = icmp eq i64 %tb, 4\n";
        $out .= "  %nboth = and i1 %nsa4, %nsb4\n";
        $out .= "  br i1 %nboth, label %nstr, label %num\n";
        $out .= "nstr:\n";
        $out .= "  %npa = and i64 %a, 281474976710655\n  %nppa = inttoptr i64 %npa to ptr\n";
        $out .= "  %npb = and i64 %b, 281474976710655\n  %nppb = inttoptr i64 %npb to ptr\n";
        $out .= "  %nc = call i64 @__mir_num_str_cmp(ptr %nppa, ptr %nppb)\n";
        $out .= "  %ne = icmp eq i64 %nc, 0\n  %nz = zext i1 %ne to i64\n  ret i64 %nz\n";
        $out .= "num:\n";
        $out .= "  %da = call double @__manticore_tagged_to_double(i64 %a)\n";
        $out .= "  %db = call double @__manticore_tagged_to_double(i64 %b)\n";
        $out .= "  %feq = fcmp oeq double %da, %db\n";
        $out .= "  %fz = zext i1 %feq to i64\n  ret i64 %fz\n";
        $out .= "chkstr:\n";
        $out .= "  %sa = icmp eq i64 %ta, 4\n  %sb = icmp eq i64 %tb, 4\n";
        $out .= "  %bothstr = and i1 %sa, %sb\n";
        $out .= "  br i1 %bothstr, label %scmp, label %fschk\n";
        $out .= "scmp:\n";
        $out .= "  %pa = and i64 %a, 281474976710655\n  %ppa = inttoptr i64 %pa to ptr\n";
        $out .= "  %pb = and i64 %b, 281474976710655\n  %ppb = inttoptr i64 %pb to ptr\n";
        $out .= "  %se = call i1 @__mir_str_eq(ptr %ppa, ptr %ppb)\n  %sz = zext i1 %se to i64\n  ret i64 %sz\n";
        // A float against a non-numeric string: only ±INF can match.
        $out .= "fschk:\n";
        $out .= "  %fa = icmp eq i64 %ta, 6\n  %fb = icmp eq i64 %tb, 6\n";
        $out .= "  %fs1 = and i1 %fa, %sb\n  %fs2 = and i1 %fb, %sa\n  %fs = or i1 %fs1, %fs2\n";
        $out .= "  br i1 %fs, label %fsc, label %raw\n";
        $out .= "fsc:\n";
        $out .= "  %fv = select i1 %fs1, i64 %a, i64 %b\n  %sv = select i1 %fs1, i64 %b, i64 %a\n";
        $out .= "  %fd = call double @__manticore_tagged_to_double(i64 %fv)\n";
        $out .= "  %svp = and i64 %sv, 281474976710655\n  %svpp = inttoptr i64 %svp to ptr\n";
        $out .= "  %fse = call i1 @__mir_inf_str_eq(double %fd, ptr %svpp)\n  %fsz = zext i1 %fse to i64\n  ret i64 %fsz\n";
        $out .= "raw:\n";
        $out .= "  %req = icmp eq i64 %a, %b\n  %rz = zext i1 %req to i64\n  ret i64 %rz\n}\n";

        // __manticore_tagged_strict_eq(a,b) -> i64 (0/1)
        // The inlined front: two int-tagged words are equal exactly when the
        // words are (php-cs-fixer compares token ids this way millions of times).
        $out .= "define i64 @__manticore_tagged_strict_eq(i64 %a, i64 %b) alwaysinline {\nentry:\n";
        $out .= "  %ha = lshr i64 %a, 48\n  %hb = lshr i64 %b, 48\n  %ia = icmp eq i64 %ha, 65521\n  %ib = icmp eq i64 %hb, 65521\n  %ii = and i1 %ia, %ib\n";
        $out .= "  br i1 %ii, label %fast, label %slow\nfast:\n  %fe = icmp eq i64 %a, %b\n  %fz = zext i1 %fe to i64\n  ret i64 %fz\n";
        $out .= "slow:\n  %sr = call i64 @__manticore_tagged_strict_eq_slow(i64 %a, i64 %b)\n  ret i64 %sr\n}\n";
        $out .= "define i64 @__manticore_tagged_strict_eq_slow(i64 %a, i64 %b) noinline {\nentry:\n";
        $out .= "  %ta = call i64 @__manticore_tag(i64 %a)\n  %tb = call i64 @__manticore_tag(i64 %b)\n";
        $out .= "  %same = icmp eq i64 %ta, %tb\n";
        $out .= "  br i1 %same, label %chk, label %ne\n";
        $out .= "chk:\n";
        // Two INTS compare by value: an int that does not fit the 48-bit inline
        // form rides a heap box ({@see boxIntRuntime}), a fresh one per boxing, so
        // two equal big ints are two different words. A pointer-sized id —
        // spl_object_id on a heap above bit 47 (Linux arm64) — is exactly that.
        $out .= "  %isint = icmp eq i64 %ta, 1\n";
        $out .= "  br i1 %isint, label %ints, label %chkarr\n";
        $out .= "ints:\n";
        $out .= "  %ua = call i64 @__manticore_unbox_int(i64 %a)\n";
        $out .= "  %ub = call i64 @__manticore_unbox_int(i64 %b)\n";
        $out .= "  %ie = icmp eq i64 %ua, %ub\n  %iz = zext i1 %ie to i64\n  ret i64 %iz\n";
        $out .= "chkarr:\n";
        // Same tag: an ARRAY needs the recursive by-value `===` (same pairs, in
        // order); an OBJECT stays raw-bit identity, which is what PHP's `===`
        // means for objects.
        $out .= "  %isarr = icmp eq i64 %ta, 7\n";
        $out .= "  br i1 %isarr, label %arrs, label %chkstr2\n";
        $out .= "arrs:\n";
        $out .= "  %apa = and i64 %a, 281474976710655\n";
        $out .= "  %apap = inttoptr i64 %apa to ptr\n";
        $out .= "  %apb = and i64 %b, 281474976710655\n";
        $out .= "  %apbp = inttoptr i64 %apb to ptr\n";
        $out .= "  %ase = call i1 @__mir_array_strict_eq(ptr %apap, i64 6, ptr %apbp, i64 6)\n";
        $out .= "  %asez = zext i1 %ase to i64\n  ret i64 %asez\n";
        $out .= "chkstr2:\n";
        $out .= "  %isstr = icmp eq i64 %ta, 4\n";
        $out .= "  br i1 %isstr, label %scmp, label %chkflt\n";
        // Two FLOATS by value: `NAN === NAN` is false in php (and `0.0 === -0.0`
        // true) — the words compared raw said the opposite of both.
        $out .= "chkflt:\n";
        $out .= "  %isflt = icmp eq i64 %ta, 6\n";
        $out .= "  br i1 %isflt, label %flts, label %raw\n";
        $out .= "flts:\n";
        $out .= "  %fa = call double @__manticore_tagged_to_double(i64 %a)\n  %fb = call double @__manticore_tagged_to_double(i64 %b)\n";
        $out .= "  %fe = fcmp oeq double %fa, %fb\n  %fez = zext i1 %fe to i64\n  ret i64 %fez\n";
        $out .= "scmp:\n";
        $out .= "  %pa = and i64 %a, 281474976710655\n  %ppa = inttoptr i64 %pa to ptr\n";
        $out .= "  %pb = and i64 %b, 281474976710655\n  %ppb = inttoptr i64 %pb to ptr\n";
        $out .= "  %se = call i1 @__mir_str_eq(ptr %ppa, ptr %ppb)\n  %sz = zext i1 %se to i64\n  ret i64 %sz\n";
        $out .= "raw:\n";
        $out .= "  %req = icmp eq i64 %a, %b\n  %rz = zext i1 %req to i64\n  ret i64 %rz\n";
        $out .= "ne:\n  ret i64 0\n}\n";

        // __mir_str_loose_eq(a,b) -> i1 — PHP `==` on two strings: equal bytes,
        // OR both NUMERIC and numerically equal ("1.0" == "1", "1e2" == "100",
        // " 1" == "1"). Byte equality is tried FIRST so the common case stays a
        // memcmp and only a mismatch pays for the two strtod probes.
        $out .= "\ndefine i1 @__mir_str_loose_eq(ptr %a, ptr %b) {\nentry:\n";
        $out .= "  %be = call i1 @__mir_str_eq(ptr %a, ptr %b)\n";
        $out .= "  br i1 %be, label %yes, label %chknum\n";
        $out .= "chknum:\n";
        $out .= "  %an = call i1 @__mir_is_numeric_str(ptr %a)\n";
        $out .= "  br i1 %an, label %chkb, label %no\n";
        $out .= "chkb:\n  %bn = call i1 @__mir_is_numeric_str(ptr %b)\n";
        $out .= "  br i1 %bn, label %num, label %no\n";
        $out .= "num:\n";
        $out .= "  %nc = call i64 @__mir_num_str_cmp(ptr %a, ptr %b)\n";
        $out .= "  %eq = icmp eq i64 %nc, 0\n  ret i1 %eq\n";
        $out .= "yes:\n  ret i1 true\n";
        $out .= "no:\n  ret i1 false\n}\n";

        // __mir_str_loose_cmp(a,b) -> i64 (-1/0/1) — PHP `<=>` on two strings:
        // both NUMERIC compare as numbers, anything else byte-wise.
        $out .= "\ndefine i64 @__mir_str_loose_cmp(ptr %a, ptr %b) {\nentry:\n";
        $out .= "  %an = call i1 @__mir_is_numeric_str(ptr %a)\n";
        $out .= "  br i1 %an, label %chkb, label %bytes\n";
        $out .= "chkb:\n";
        $out .= "  %bn = call i1 @__mir_is_numeric_str(ptr %b)\n";
        $out .= "  br i1 %bn, label %num, label %bytes\n";
        $out .= "num:\n";
        $out .= "  %r = call i64 @__mir_num_str_cmp(ptr %a, ptr %b)\n  ret i64 %r\n";
        $out .= "bytes:\n";
        $out .= "  %c = call i64 @__mir_str_cmp(ptr %a, ptr %b)\n  ret i64 %c\n}\n";
        return $out;
    }

    /**
     * Dynamic `cellA <op> cellB` for `+ - *`: PHP promotes to float iff either
     * operand is a float, else integer. Each helper checks the two tags, and on
     * a float tag (6) on either side does the float op over tagged_to_double and
     * re-boxes a float cell, otherwise the integer op over tagged_to_int and
     * re-boxes an int cell. Operands are always boxed cells (emitTaggedArith).
     */
    private function taggedArithRuntime(): string
    {
        return $this->cellNumIsFloatRuntime()
            . $this->taggedArithOne('add', 'add', 'fadd')
            . $this->taggedArithOne('sub', 'sub', 'fsub')
            . $this->taggedArithOne('mul', 'mul', 'fmul');
    }

    /**
     * `__mir_cell_num_is_float(cell) -> i1` — whether a numeric operand takes
     * the FLOAT arm: a float cell, or a STRING cell whose numeric prefix is a
     * float literal (`"2.5"`, `"1e3"` — php's `"2.5" + 1` is 3.5, not 3). An
     * int / bool / null string-free operand answers false.
     */
    private function cellNumIsFloatRuntime(): string
    {
        $this->rt->needsStrtol = true;
        $out  = "\ndefine i1 @__mir_cell_num_is_float(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  %ts = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %ts, 15\n";
        $out .= "  %tag = select i1 %istag, i64 %nib, i64 6\n";
        $out .= "  %isf = icmp eq i64 %tag, 6\n";
        $out .= "  %iss = icmp eq i64 %tag, 4\n";
        $out .= "  br i1 %iss, label %str, label %done\n";
        $out .= "str:\n";
        $out .= "  %sp = and i64 %v, 281474976710655\n";
        $out .= "  %sptr = inttoptr i64 %sp to ptr\n";
        $out .= "  %endp = alloca ptr\n";
        $out .= "  %iv = call i64 @strtol(ptr %sptr, ptr %endp, i32 10)\n";
        $out .= "  %e = load ptr, ptr %endp\n";
        $out .= "  %c = load i8, ptr %e\n";
        $out .= "  %isdot = icmp eq i8 %c, 46\n";
        $out .= "  %ise = icmp eq i8 %c, 101\n";
        $out .= "  %isE = icmp eq i8 %c, 69\n";
        $out .= "  %f1 = or i1 %isdot, %ise\n";
        $out .= "  %f2 = or i1 %f1, %isE\n";
        $out .= "  ret i1 %f2\n";
        $out .= "done:\n";
        $out .= "  ret i1 %isf\n";
        $out .= "}\n";
        return $out;
    }

    private function taggedArithOne(string $name, string $iop, string $fop): string
    {
        // PHP promotes an int op to float on overflow. The signed-overflow
        // intrinsic gives {result, overflow-bit}; on overflow re-do the op in
        // double and box a float cell, mirroring Zend.
        $intr = $iop === 'add' ? 'sadd' : ($iop === 'sub' ? 'ssub' : 'smul');
        $out  = "\ndefine i64 @__manticore_tagged_" . $name . "(i64 %a, i64 %b) {\n";
        // Two INLINE int cells (tag 1, 48-bit payload) — the loop counters and
        // offsets of erased code — compute and re-box without a single call;
        // only a result past the inline range (or a non-int operand) takes the
        // general path below.
        $ih = (string)((1 << 48) | \PHP_INT_MIN | 0x7FF0000000000000);
        $out .= "entry:\n";
        $out .= "  %qah = and i64 %a, -281474976710656\n";
        $out .= "  %qbh = and i64 %b, -281474976710656\n";
        $out .= "  %qai = icmp eq i64 %qah, " . $ih . "\n";
        $out .= "  %qbi = icmp eq i64 %qbh, " . $ih . "\n";
        $out .= "  %qii = and i1 %qai, %qbi\n";
        $out .= "  br i1 %qii, label %qfast, label %slow\n";
        $out .= "qfast:\n";
        $out .= "  %qas = shl i64 %a, 16\n  %qa = ashr i64 %qas, 16\n";
        $out .= "  %qbs = shl i64 %b, 16\n  %qb = ashr i64 %qbs, 16\n";
        $out .= "  %qov = call {i64, i1} @llvm." . $intr . ".with.overflow.i64(i64 %qa, i64 %qb)\n";
        $out .= "  %qr = extractvalue {i64, i1} %qov, 0\n  %qo = extractvalue {i64, i1} %qov, 1\n";
        $out .= "  %qrs = shl i64 %qr, 16\n  %qrb = ashr i64 %qrs, 16\n";
        $out .= "  %qfit = icmp eq i64 %qrb, %qr\n  %qnov = xor i1 %qo, true\n  %qok = and i1 %qfit, %qnov\n";
        $out .= "  br i1 %qok, label %qbox, label %slow\n";
        $out .= "qbox:\n";
        $out .= "  %qpl = and i64 %qr, 281474976710655\n  %qw = or i64 %qpl, " . $ih . "\n  ret i64 %qw\n";
        $out .= "slow:\n";
        $out .= "  %aistag = icmp ugt i64 %a, -4503599627370496\n";
        $out .= "  %tas = lshr i64 %a, 48\n";
        $out .= "  %tan = and i64 %tas, 15\n";
        $out .= "  %taa = select i1 %aistag, i64 %tan, i64 6\n";
        $out .= "  %bistag = icmp ugt i64 %b, -4503599627370496\n";
        $out .= "  %tbs = lshr i64 %b, 48\n";
        $out .= "  %tbn = and i64 %tbs, 15\n";
        $out .= "  %tbb = select i1 %bistag, i64 %tbn, i64 6\n";
        // `+` of two ARRAY cells is php's union, not arithmetic (erased operands:
        // `$this->m[$k] += $p` over a bare-array property).
        if ($name === 'add') {
            $out .= "  %aar = icmp eq i64 %taa, 7\n  %bar = icmp eq i64 %tbb, 7\n  %bothar = and i1 %aar, %bar\n";
            $out .= "  br i1 %bothar, label %arrs, label %nums\n";
            $out .= "arrs:\n";
            $out .= "  %apa = and i64 %a, 281474976710655\n  %apap = inttoptr i64 %apa to ptr\n";
            $out .= "  %apb = and i64 %b, 281474976710655\n  %apbp = inttoptr i64 %apb to ptr\n";
            $out .= "  %aun = call ptr @__mir_array_union(ptr %apap, ptr %apbp)\n";
            $out .= "  %aunb = call i64 @__manticore_box_array(ptr %aun)\n  ret i64 %aunb\n";
            $out .= "nums:\n";
        }
        $out .= "  %afl = call i1 @__mir_cell_num_is_float(i64 %a)\n";
        $out .= "  %bfl = call i1 @__mir_cell_num_is_float(i64 %b)\n";
        $out .= "  %isf = or i1 %afl, %bfl\n";
        $out .= "  br i1 %isf, label %flt, label %int\n";
        $out .= "flt:\n";
        $out .= "  %fa = call double @__manticore_tagged_to_double(i64 %a)\n";
        $out .= "  %fb = call double @__manticore_tagged_to_double(i64 %b)\n";
        $out .= "  %fr = " . $fop . " double %fa, %fb\n";
        $out .= "  %fboxed = call i64 @__manticore_box_float(double %fr)\n";
        $out .= "  ret i64 %fboxed\n";
        $out .= "int:\n";
        $out .= "  %ia = call i64 @__manticore_tagged_to_int(i64 %a)\n";
        $out .= "  %ib = call i64 @__manticore_tagged_to_int(i64 %b)\n";
        $out .= "  %ovf = call {i64, i1} @llvm." . $intr . ".with.overflow.i64(i64 %ia, i64 %ib)\n";
        $out .= "  %ir = extractvalue {i64, i1} %ovf, 0\n";
        $out .= "  %obit = extractvalue {i64, i1} %ovf, 1\n";
        $out .= "  br i1 %obit, label %promo, label %okint\n";
        $out .= "okint:\n";
        $out .= "  %iboxed = call i64 @__manticore_box_int(i64 %ir)\n";
        $out .= "  ret i64 %iboxed\n";
        $out .= "promo:\n";
        $out .= "  %pa = sitofp i64 %ia to double\n";
        $out .= "  %pb = sitofp i64 %ib to double\n";
        $out .= "  %pr = " . $fop . " double %pa, %pb\n";
        $out .= "  %pboxed = call i64 @__manticore_box_float(double %pr)\n";
        $out .= "  ret i64 %pboxed\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * Truthiness of a NaN-boxed cell → i64 0/1 (PHP semantics): int≠0, bool bit,
     * null→0, string truthy unless "" or "0", float≠0.0, array non-empty, object
     * always true. A raw cell can't be tested with `icmp ne i64 v, 0` — a boxed
     * `0`/`false`/`""` has non-zero tag bits and would read truthy.
     */
    /**
     * `%alen` = the LIVE element count of the array at `%aptr`: the physical
     * length minus the tombstone counter, exactly as count() reads it
     * ({@see EmitLlvmBuiltins::biCount}). The bare length word counts every
     * unset entry, so `$a = ['x']; unset($a[0]); if (!$a)` read the emptied
     * array as truthy.
     */
    private function arrayLiveCountIr(): string
    {
        return "  %aphys = load i64, ptr %aptr\n"
            . '  %aflp = getelementptr inbounds i8, ptr %aptr, i64 '
            . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n"
            . "  %afl = load i64, ptr %aflp\n"
            . '  %atsh = lshr i64 %afl, ' . (string)\Compile\MemoryAbi::ARRAY_TOMB_SHIFT . "\n"
            . '  %atomb = and i64 %atsh, ' . (string)\Compile\MemoryAbi::ARRAY_TOMB_VALUE_MASK . "\n"
            . "  %alen = sub i64 %aphys, %atomb\n";
    }

    private function taggedTruthyRuntime(): string
    {
        $out  = "\ndefine i64 @__manticore_tagged_truthy(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %istag = icmp ugt i64 %v, -4503599627370496\n";
        $out .= "  %ts = lshr i64 %v, 48\n";
        $out .= "  %nib = and i64 %ts, 15\n";
        $out .= "  %tag = select i1 %istag, i64 %nib, i64 6\n";
        $out .= "  switch i64 %tag, label %asint [\n";
        $out .= "    i64 2, label %asbool\n";
        $out .= "    i64 3, label %asnull\n";
        $out .= "    i64 4, label %asstr\n";
        $out .= "    i64 6, label %asfloat\n";
        $out .= "    i64 7, label %asarray\n";
        $out .= "    i64 8, label %astrue\n";
        $out .= "  ]\n";
        $out .= "asint:\n";
        $out .= "  %i = call i64 @__manticore_unbox_int(i64 %v)\n";
        $out .= "  %inz = icmp ne i64 %i, 0\n";
        $out .= "  %ir = zext i1 %inz to i64\n";
        $out .= "  ret i64 %ir\n";
        $out .= "asbool:\n";
        $out .= "  %bb = and i64 %v, 1\n";
        $out .= "  ret i64 %bb\n";
        $out .= "asnull:\n";
        $out .= "  ret i64 0\n";
        $out .= "asfloat:\n";
        $out .= \Compile\Mir\RuntimeLibrary::denormDecodeIr('%vdec', '%v', 'dn') . "  %fd = bitcast i64 %vdec to double\n";
        $out .= "  %fnz = fcmp une double %fd, 0.000000e+00\n";
        $out .= "  %fr = zext i1 %fnz to i64\n";
        $out .= "  ret i64 %fr\n";
        $out .= "asarray:\n";
        $out .= "  %ap = and i64 %v, 281474976710655\n";
        $out .= "  %anull = icmp eq i64 %ap, 0\n";
        $out .= "  br i1 %anull, label %sfalse, label %aload\n";
        $out .= "aload:\n";
        $out .= "  %aptr = inttoptr i64 %ap to ptr\n";
        $out .= $this->arrayLiveCountIr();
        $out .= "  %ane = icmp ne i64 %alen, 0\n";
        $out .= "  %ar = zext i1 %ane to i64\n";
        $out .= "  ret i64 %ar\n";
        $out .= "astrue:\n";
        $out .= "  ret i64 1\n";
        // string: falsy iff "" (byte0==0) or "0" (byte0=='0' && byte1==0).
        $out .= "asstr:\n";
        $out .= "  %sp = and i64 %v, 281474976710655\n";
        $out .= "  %snull = icmp eq i64 %sp, 0\n";
        $out .= "  br i1 %snull, label %sfalse, label %sload\n";
        $out .= "sload:\n";
        $out .= "  %sptr = inttoptr i64 %sp to ptr\n";
        $out .= "  %c0 = load i8, ptr %sptr\n";
        $out .= "  %empty = icmp eq i8 %c0, 0\n";
        $out .= "  br i1 %empty, label %sfalse, label %schk0\n";
        $out .= "schk0:\n";
        $out .= "  %isz = icmp eq i8 %c0, 48\n";
        $out .= "  br i1 %isz, label %schkb1, label %strue\n";
        $out .= "schkb1:\n";
        $out .= "  %p1 = getelementptr inbounds i8, ptr %sptr, i64 1\n";
        $out .= "  %c1 = load i8, ptr %p1\n";
        $out .= "  %c1z = icmp eq i8 %c1, 0\n";
        $out .= "  br i1 %c1z, label %sfalse, label %strue\n";
        $out .= "strue:\n  ret i64 1\n";
        $out .= "sfalse:\n  ret i64 0\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * A value kind that NaN-boxes in place (a single box_* with no buffer
     * rebuild): scalars, string (box_ptr), object (box_object), a closure
     * (box_object too — the same cell a closure LITERAL, typed
     * `obj<__closure_N>`, already makes; a `callable` param is the SAME struct
     * under KIND_CLOSURE, and refusing it here kept every `mixed $cb = null`
     * slot that ever took one RAW, so its null default was a bare 0 that a
     * local copy read back as a double and then CALLED), and an already-boxed
     * cell. A concrete array/assoc would REBUILD (boxToCell copies into a fresh
     * cell-array — wrong for a co-owned / SPL backing slot) and unknown/generator
     * mis-box, so those keep the slot RAW. A boxed object cell var_dumps /
     * `instanceof`s / dispatches correctly; a chained `$cell->prop` still
     * needs instanceof narrowing (see inferPropertyAccess path-narrowing) —
     * unguarded it hits the bag path.
     */
    /** The property name when $n uses `$obj->name` as a RAW array base that must
     *  keep a raw buffer — an element WRITE (`$this->p[...] = `). A read-only
     *  index (`$x = $this->p[$k]`) and a FOREACH are NOT counted: both work fine
     *  on a boxed cell-array, and boxing preserves the element's type on read-back
     *  (`is_array($c->data['x'])`). An SPL backing slot always element-writes, so
     *  its writes still mark it raw regardless of its reads / foreach. */
    private function cellPropArrayBaseName(Node $n): ?string
    {
        $base = null;
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $base = $n->array;
        }
        if ($base !== null && $base->kind === Node::KIND_PROPERTY_ACCESS) {
            return $base->property;
        }
        return null;
    }

    /** The cellProp flag key when `$n` uses `$obj->name` as a RAW array base —
     *  `declaringClass::name` (bare name if the receiver class is erased), else
     *  null. The class-qualified counterpart of {@see cellPropArrayBaseName}. */
    private function cellPropArrayBaseKey(Node $n): ?string
    {
        $base = null;
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $base = $n->array;
        }
        if ($base !== null && $base->kind === Node::KIND_PROPERTY_ACCESS) {
            return $this->cellPropKey($base->object->type->class ?? '', $base->property);
        }
        return null;
    }

    /** The class that DECLARES `$prop`, walking `$class` up its parent chain —
     *  so an inherited property shares ONE cellProp key across the hierarchy.
     *  Falls back to `$class` when unresolved. */
    private function cellPropDeclClass(string $class, string $prop): string
    {
        $c = $class;
        $seen = [];
        while ($c !== '' && isset($this->classes[$c]) && !isset($seen[$c])) {
            $seen[$c] = true;
            $cd = $this->classes[$c];
            $p = $cd->parent;
            if ($p === '' || !isset($this->classes[$p])
                || !isset($this->classes[$p]->propertyTypes[$prop])) {
                return $c;
            }
            $c = $p;
        }
        return $class;
    }

    /** The cellProp flag key for a property USE on a receiver of `$class`:
     *  `declaringClass::prop` when the class is known, else the bare name (a
     *  conservative global key for an erased receiver). {@see cellPropBoxed}. */
    private function cellPropKey(string $class, string $prop): string
    {
        return $class === '' ? $prop : $this->cellPropDeclClass($class, $prop) . '::' . $prop;
    }

    /**
     * A cell/`mixed` property is self-describing: a boxed NULL default and a
     * box at every store — an array boxed FLAT (the buffer under a tag, its
     * element hint intact), a scalar/string/object by its static kind. ONE
     * repr per storage, decided by the declaration alone; every read trusts
     * it and every element consumer of the cell base decodes by the hint.
     *
     * It used to be decided by a usage census (raw when the slot only ever
     * held arrays, or was an element-written base, or a vec with no tag-read
     * signal …) while the READ side was typed by the declaration — two
     * predicates over one word. `$o->u = [5]; var_dump($o->u)` printed a
     * denormal, an SPL key buffer read whole came back as float(2.16E-314),
     * and a raw slot could never be released by tag (a leak per overwrite).
     */
    private function cellPropBoxed(?Type $ptype, string $class, string $prop): bool
    {
        return \Compile\Mir\Ownership::cellPropBoxed($ptype);
    }

    private function emitStringConst(StringConst $n): string
    {
        $sc = $n;
        $id = $this->pool->intern($sc->value);
        $this->lastValue = $this->strLitId($id);
        $this->lastValueType = 'ptr';
        return '';
    }

    /**
     * Coerce `$this->lastValue` (current $lastValueType) to the
     * given target type. Emits an instruction when a real cast is
     * needed; otherwise returns ''.
     */
    /**
     * The merged `??` value travels in an i64 slot. A FLOAT-typed result went
     * in as its bit pattern, so it has to come out as a double again: left as
     * `i64`, the next conversion read the bits as an integer (`(float)($a[0]
     * ?? 0.0)` over a float list answered 4.59e18 for 0.1).
     */
    private function coalesceFloatResult(Node $n, bool $wantCell): string
    {
        if ($wantCell || $n->type->kind !== Type::KIND_FLOAT) { return ''; }
        $d = $this->ssa->allocReg();
        $out = '  ' . $d . ' = bitcast i64 ' . $this->lastValue . " to double\n";
        $this->lastValue = $d;
        $this->lastValueType = 'double';
        return $out;
    }

    private function coerceTo(string $target): string
    {
        if ($this->lastValueType === $target) { return ''; }
        if ($target === 'double' && $this->lastValueType === 'i64') {
            $reg = $this->ssa->allocReg();
            $out = '  ' . $reg . ' = sitofp i64 ' . $this->lastValue . " to double\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'double';
            return $out;
        }
        if ($target === 'i64' && $this->lastValueType === 'double') {
            $reg = $this->ssa->allocReg();
            $out = '  ' . $reg . ' = fptosi double ' . $this->lastValue . " to i64\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return $out;
        }
        return '';
    }

    private function emitArith(Node $self, Node $left, Node $right, string $intOp, string $floatOp): string
    {
        $toFloat = $this->floatSink;
        $this->floatSink = false;
        // an int|float result over int / float / int|float operands: the unboxed pair (EmitLlvmNum)
        if (self::numNode($self)) {
            return $this->emitNumBox($self);
        }
        // A numeric (int|float) cell result is dynamically int-or-float — its
        // runtime tag decides — so route to __manticore_tagged_<op>: box both
        // operands, the helper promotes to float iff either is float and
        // re-boxes a cell. Only a NUMERIC cell (Type::isNumericCell, from an
        // int|float union); a plain mixed cell falls through to the integer path,
        // which the compiler's own untyped-param arithmetic relies on.
        if ($self->type->isNumericCell()) {
            return $this->emitTaggedArith($left, $right, $intOp);
        }
        // Array `+` is PHP's UNION operator (left keys win, right fills the
        // gaps), not a numeric add — without this the integer path below emits
        // `add i64 ptr, ptr` and the result reads back as a bogus int. Only
        // `add` can land here with an array type: `-`/`*` on arrays is a
        // TypeError in PHP. InferNodes::inferAdd types the node KIND_ARRAY,
        // which is also what makes InferAllocKind/InsertMemoryOps own+release
        // the fresh result.
        if ($intOp === 'add' && $self->type->kind === Type::KIND_ARRAY) {
            return $this->emitArrayUnion($left, $right, $self->type);
        }
        $isFloat = $self->type->kind === Type::KIND_FLOAT;
        $target = $isFloat ? 'double' : 'i64';
        $op = $isFloat ? $floatOp : $intOp;
        if ($isFloat && self::numFloatOperand($left)) {
            $out = $this->emitNumDouble($left);
        } else {
            $out = $isFloat ? $this->emitNodeFloatSink($left) : $this->emitNode($left);
            $out .= $this->cellArithGuard($left, $left, $right, $intOp);
            $out .= $this->coerceArithOperand($left, $isFloat);
        }
        $l = $this->lastValue;
        if ($isFloat && self::numFloatOperand($right)) {
            $out .= $this->emitNumDouble($right);
        } else {
            $out .= $isFloat ? $this->emitNodeFloatSink($right) : $this->emitNode($right);
            $out .= $this->cellArithGuard($right, $left, $right, $intOp);
            $out .= $this->coerceArithOperand($right, $isFloat);
        }
        $r = $this->lastValue;
        if ($op === 'srem') {
            return $out . $this->emitIntRem($l, $r, $right);
        }
        if (!$isFloat && $self->type->kind === Type::KIND_INT && $this->lastValueType === 'i64') {
            return $out . $this->emitCheckedInt($intOp, $l, $r, $toFloat);
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = ' . $op . ' ' . $target . ' ' . $l . ', ' . $r . "\n";
        $this->lastValue = $reg;
        $this->lastValueType = $target;
        return $out;
    }

    /**
     * A `mixed` operand that is an array or a non-numeric string is php's
     * TypeError ("Unsupported operand types: string + int"); the cell would
     * otherwise be read as an int. The operand names come from the operands
     * themselves when they are plain loads or literals (re-read only inside the
     * cold throw block), else from their static types.
     */
    private function cellArithGuard(Node $operand, Node $left, Node $right, string $intOp): string
    {
        if ($operand->type->kind !== Type::KIND_CELL) { return ''; }
        $this->rt->needsCellToIntArg = true;
        $this->rt->needsStrtol = true;
        $sym = ['add' => '+', 'sub' => '-', 'mul' => '*', 'srem' => '%'][$intOp] ?? '';
        if ($sym === '') { return ''; }
        $bad = $this->ssa->allocReg();
        $cnd = $this->ssa->allocReg();
        $out = '  ' . $bad . ' = call i32 @__manticore_cell_int_bad(i64 ' . $this->lastValue . ")\n";
        $out .= '  ' . $cnd . ' = icmp ugt i32 ' . $bad . ", 1\n";
        return $out . $this->cellArithThrow($cnd, $left, $right, $sym);
    }

    /**
     * `+` over two CELL words, after both are evaluated: two ARRAYS are php's
     * union (`$_SERVER += $_ENV`), which `__manticore_tagged_add` answers; an
     * array beside anything else, or a non-numeric string, is the TypeError.
     * Guarding each side alone threw on the union.
     */
    private function cellAddGuard(Node $left, Node $right, string $l, string $r): string
    {
        if ($left->type->kind !== Type::KIND_CELL && $right->type->kind !== Type::KIND_CELL) { return ''; }
        $this->rt->needsCellToIntArg = true;
        $this->rt->needsStrtol = true;
        $out = '';
        $codes = [];
        foreach ([[$left, $l], [$right, $r]] as $side) {
            if ($side[0]->type->kind !== Type::KIND_CELL) { $codes[] = '0'; continue; }
            $b = $this->ssa->allocReg();
            $out .= '  ' . $b . ' = call i32 @__manticore_cell_int_bad(i64 ' . $side[1] . ")\n";
            $codes[] = $b;
        }
        $lb = $this->ssa->allocReg();
        $rb = $this->ssa->allocReg();
        $la = $this->ssa->allocReg();
        $ra = $this->ssa->allocReg();
        $any = $this->ssa->allocReg();
        $both = $this->ssa->allocReg();
        $nb = $this->ssa->allocReg();
        $cnd = $this->ssa->allocReg();
        $out .= '  ' . $lb . ' = icmp ugt i32 ' . $codes[0] . ", 1\n";
        $out .= '  ' . $rb . ' = icmp ugt i32 ' . $codes[1] . ", 1\n";
        $out .= '  ' . $la . ' = icmp eq i32 ' . $codes[0] . ", 2\n";
        $out .= '  ' . $ra . ' = icmp eq i32 ' . $codes[1] . ", 2\n";
        $out .= '  ' . $any . ' = or i1 ' . $lb . ', ' . $rb . "\n";
        $out .= '  ' . $both . ' = and i1 ' . $la . ', ' . $ra . "\n";
        $out .= '  ' . $nb . ' = xor i1 ' . $both . ", true\n";
        $out .= '  ' . $cnd . ' = and i1 ' . $any . ', ' . $nb . "\n";
        return $out . $this->cellArithThrow($cnd, $left, $right, '+');
    }

    /** The cold `Unsupported operand types: L op R` TypeError under the i1 `$cnd`. */
    private function cellArithThrow(string $cnd, Node $left, Node $right, string $sym): string
    {
        $head = 'Unsupported operand types: ';
        $mid = ' ' . $sym . ' ';
        $st = static fn (Node $n): string => $n->type->kind === Type::KIND_CELL ? 'mixed' : $n->type->toString();
        $rt = static fn (Node $n): bool => $n->type->kind === Type::KIND_CELL && $n->kind === Node::KIND_LOAD_LOCAL;
        $lit = static fn (string $t): \Compile\Mir\StringConst => new \Compile\Mir\StringConst($t, Type::string_());
        $dbg = static fn (Node $n): Call => new Call('get_debug_type', [$n], Type::string_());
        // Constant pieces fold into one literal: a Concat in the cold block is not free of emitter state.
        if (!$rt($left) && !$rt($right)) {
            $msg = $lit($head . $st($left) . $mid . $st($right));
        } else {
            $msg = new \Compile\Mir\Concat(
                new \Compile\Mir\Concat($lit($head), $rt($left) ? $dbg($left) : $lit($st($left))),
                new \Compile\Mir\Concat($lit($mid), $rt($right) ? $dbg($right) : $lit($st($right))),
            );
        }
        $saved = $this->lastValue;
        $savedT = $this->lastValueType;
        $thr = new Call('__mir_throw_type_error', [$msg], Type::cell());
        $thr = $this->emitThrowNodeIf($cnd, $thr);
        $this->lastValue = $saved;
        $this->lastValueType = $savedT;
        return $thr;
    }

    /** Branch on the i1 `$cond` into a cold block that evaluates `$thrower` (a throwing call). */
    private function emitThrowNodeIf(string $cond, Node $thrower): string
    {
        $thr = $this->ssa->allocLabel('arith.throw');
        $ok = $this->ssa->allocLabel('arith.ok');
        $out = '  br i1 ' . $cond . ', label %' . $thr . ', label %' . $ok . "\n";
        $out .= $thr . ":\n";
        $savedB = $this->lastCallWasBuiltin;
        $out .= $this->emitNode($thrower);
        $this->lastCallWasBuiltin = $savedB;
        $out .= '  br label %' . $ok . "\n";
        $out .= $ok . ":\n";
        return $out;
    }

    /**
     * Emit `$operand` for a consumer that converts an int `+ - *` result to float at once:
     * the op promotes to float on overflow, as php does, instead of throwing.
     */
    private function emitNodeFloatSink(Node $v): string
    {
        $k = $v->kind;
        if (($k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL) && $v->type->kind === Type::KIND_INT) {
            $this->floatSink = true;
            $out = $this->emitNode($v);
            $this->floatSink = false;
            return $out;
        }
        return $this->emitNode($v);
    }

    /**
     * Int `+ - *` with php's overflow answered, not wrapped: `llvm.s{add,sub,mul}.with.overflow`.
     * The overflow arm is cold: an int context throws ArithmeticError; a float sink (`$toFloat`)
     * recomputes in double and the result is that double (a select, no branch).
     */
    private function emitCheckedInt(string $op, string $l, string $r, bool $toFloat): string
    {
        $intr = $op === 'add' ? 'sadd' : ($op === 'sub' ? 'ssub' : 'smul');
        $decl = 'llvm.' . $intr . '.with.overflow.i64';
        $this->libcExtra[$decl] = 'declare {i64, i1} @' . $decl . '(i64, i64)';
        $p = $this->ssa->allocReg();
        $v = $this->ssa->allocReg();
        $o = $this->ssa->allocReg();
        $out = '  ' . $p . ' = call {i64, i1} @' . $decl . '(i64 ' . $l . ', i64 ' . $r . ")\n";
        $out .= '  ' . $v . ' = extractvalue {i64, i1} ' . $p . ", 0\n";
        $out .= '  ' . $o . ' = extractvalue {i64, i1} ' . $p . ", 1\n";
        if ($toFloat) {
            $fl = $this->ssa->allocReg();
            $fr = $this->ssa->allocReg();
            $fv = $this->ssa->allocReg();
            $fo = $this->ssa->allocReg();
            $res = $this->ssa->allocReg();
            $out .= '  ' . $fl . ' = sitofp i64 ' . $l . " to double\n";
            $out .= '  ' . $fr . ' = sitofp i64 ' . $r . " to double\n";
            $out .= '  ' . $fo . ' = ' . ['add' => 'fadd', 'sub' => 'fsub', 'mul' => 'fmul'][$op] . ' double ' . $fl . ', ' . $fr . "\n";
            $out .= '  ' . $fv . ' = sitofp i64 ' . $v . " to double\n";
            $out .= '  ' . $res . ' = select i1 ' . $o . ', double ' . $fo . ', double ' . $fv . "\n";
            $this->lastValue = $res;
            $this->lastValueType = 'double';
            return $out;
        }
        $this->libcExtra['llvm.expect.i1'] = 'declare i1 @llvm.expect.i1(i1, i1)';
        $e = $this->ssa->allocReg();
        $out .= '  ' . $e . ' = call i1 @llvm.expect.i1(i1 ' . $o . ", i1 false)\n";
        $out .= $this->emitThrowIf($e, 'ArithmeticError', 'Integer overflow');
        $this->lastValue = $v;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * PHP `%`: a zero divisor throws DivisionByZeroError("Modulo by zero"), and
     * `% -1` is 0 — `srem PHP_INT_MIN, -1` traps (SIGFPE on x86_64).
     */
    private function emitIntRem(string $l, string $r, Node $right): string
    {
        $out = '';
        $known = $right->kind === Node::KIND_INT_CONST && $right->value !== 0 && $right->value !== -1;
        if (!$known) {
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = icmp eq i64 ' . $r . ", 0\n";
            $out .= $this->emitThrowIf($z, 'DivisionByZeroError', 'Modulo by zero');
            $m1 = $this->ssa->allocReg();
            $out .= '  ' . $m1 . ' = icmp eq i64 ' . $r . ", -1\n";
            $safe = $this->ssa->allocReg();
            $out .= '  ' . $safe . ' = select i1 ' . $m1 . ', i64 1, i64 ' . $r . "\n";
            $r = $safe;
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = srem i64 ' . $l . ', ' . $r . "\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** A divisor known not to be zero: a non-zero int or float literal. */
    private function isNonZeroConst(Node $n): bool
    {
        if ($n->kind === Node::KIND_INT_CONST) { return $n->value !== 0; }
        if ($n->kind === Node::KIND_FLOAT_CONST) { return $n->value != 0.0; }
        return false;
    }

    /**
     * Throw `new $class($message)` when the i1 `$cond` holds; the code after
     * continues in a fresh block. The throw sits in its own cold block, the way
     * php raises these from the operator itself.
     */
    private function emitThrowIf(string $cond, string $class, string $message, string $leaf = ''): string
    {
        $thr = $this->ssa->allocLabel('arith.throw');
        $ok = $this->ssa->allocLabel('arith.ok');
        $out = '  br i1 ' . $cond . ', label %' . $thr . ', label %' . $ok . "\n";
        $out .= $thr . ":\n";
        $saved = $this->lastValue;
        $savedT = $this->lastValueType;
        $savedB = $this->lastCallWasBuiltin;
        // A builtin that raises is a frame of its own in the trace (`$leaf`).
        $out .= $leaf !== '' ? $this->btPush($leaf, $this->btCallLine) : '';
        $out .= $this->emitNode(new \Compile\Mir\Throw_(
            new \Compile\Mir\NewObj($class, [
                new \Compile\Mir\StringConst($message, Type::string_()),
                new \Compile\Mir\IntConst(0, Type::int_()),
                new \Compile\Mir\NullConst(Type::obj('Throwable')),
            ], Type::obj($class)),
            Type::void(),
        ));
        $out .= $leaf !== '' ? $this->btPop() : '';
        $out .= '  br label %' . $ok . "\n";
        $out .= $ok . ":\n";
        $this->lastValue = $saved;
        $this->lastValueType = $savedT;
        $this->lastCallWasBuiltin = $savedB;
        return $out;
    }

    /**
     * `$a + $b` on arrays → `__mir_array_union(a, b)` (see the runtime helper in
     * UnifiedArrayRuntime). Both operands are coerced to a raw array pointer: an
     * operand that arrives as a CELL (an erased/`mixed` local holding an array)
     * is unboxed by coerceToPtr, so a boxed and a raw side union alike.
     */
    private function emitArrayUnion(Node $left, Node $right, Type $resultType): string
    {
        $out = $this->emitNode($left);
        // The union co-owns every element it copies: an owned temp operand
        // (`$v + [5 => new A]`, `f() + $d`) is dead once it ran.
        $lf = $this->mergedTempFlavor($left);
        $out .= $this->unionOperandPtr($left);
        $l = $this->lastValue;
        $lw = $this->unionTempWord;
        $out .= $this->emitNode($right);
        $rf = $this->mergedTempFlavor($right);
        $out .= $this->unionOperandPtr($right);
        $r = $this->lastValue;
        $rw = $this->unionTempWord;
        $reg = $this->ssa->allocReg();
        // The result co-owns its elements the way its owner releases them.
        $sym = '@__mir_array_union' . $this->ownerVariantSuffix($this->discardReleaseFlavor($resultType));
        $out .= '  ' . $reg . ' = call ptr ' . $sym . '(ptr ' . $l . ', ptr ' . $r . ")\n";
        if ($lf !== '') { $out .= $this->rcReleaseReg($lw, $lf); }
        if ($rf !== '') { $out .= $this->rcReleaseReg($rw, $rf); }
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * A union operand as a RAW array pointer. `coerceToPtr` only inttoptrs — it
     * does NOT strip a NaN-box — so an ERASED operand (`$m + $this->v->metadata`,
     * where the property read types cell) handed `__mir_array_union` the tagged
     * word and it dereferenced the tag bits. Mask the payload first, for the
     * same carrier kinds {@see emitInvoke} masks.
     */
    private function unionOperandPtr(Node $op): string
    {
        $k = $op->type->kind;
        if ($k !== Type::KIND_CELL && $k !== Type::KIND_UNKNOWN) {
            $out = $this->coerceToPtr();
            $w = $this->ssa->allocReg();
            $this->unionTempWord = $w;
            return $out . '  ' . $w . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
        }
        $out = $this->coerceToI64();
        // The operand as it came: a cell temp drops by its tagged word.
        $this->unionTempWord = $this->lastValue;
        $raw = $this->ssa->allocReg();
        $out .= '  ' . $raw . ' = and i64 ' . $this->lastValue . ", 281474976710655\n";
        $this->lastValue = $raw;
        $this->lastValueType = 'i64';
        return $out . $this->coerceToPtr();
    }

    /** Coerce a just-emitted arithmetic operand: to double for a float op
     *  (unboxing a cell via tagged_to_double, not bitcasting its tagged bits),
     *  to i64 + unboxCellInt for an integer op. */
    private function coerceArithOperand(Node $op, bool $isFloat): string
    {
        if ($isFloat) {
            return $this->coerceDoubleOperand($op);
        }
        // A STRING operand in integer arithmetic is PHP-coerced to its leading
        // numeric value (strtol base 10), NOT ptrtoint'd — else `"2026" + "06"`
        // adds the raw pointers. (`explode(...)[i] + …` is the canonical case.)
        if ($op->type->kind === Type::KIND_STRING) {
            $this->rt->needsStrtol = true;
            $out = $this->coerceToPtr();
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call i64 @__mir_str_to_int(ptr ' . $this->lastValue . ')' . "\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return $out;
        }
        $out = $this->coerceTo('i64');
        if ($op->type->kind === Type::KIND_CELL) {
            $out .= $this->unboxCellInt($this->lastValue);
        }
        return $out;
    }

    /** A just-emitted operand → double; a cell goes through tagged_to_double
     *  (int→sitofp, float→bits, …) instead of bitcasting the NaN-boxed bits. */
    private function coerceDoubleOperand(Node $op): string
    {
        // A STRING operand in float arithmetic → its numeric value via strtod
        // (PHP numeric-string coercion), not a bitcast of the pointer.
        if ($op->type->kind === Type::KIND_STRING) {
            $this->rt->needsStrtod = true;
            $out = $this->coerceToPtr();
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call double @__mir_php_strtod(ptr ' . $this->lastValue . ', ptr null)' . "\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'double';
            return $out;
        }
        if ($op->type->kind !== Type::KIND_CELL) {
            return $this->coerceTo('double');
        }
        $this->rt->needsTaggedToFloat = true;
        $this->rt->needsStrtod = true;
        $out = $this->coerceToI64();
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call double @__manticore_tagged_to_double(i64 ' . $this->lastValue . ")\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'double';
        return $out;
    }

    /**
     * Unbox a tagged-cell i64 carrier to its signed int payload (false →
     * 0) via __manticore_unbox_int, leaving the result in lastValue. For
     * `int|false` (strpos) operands feeding integer arithmetic/comparison.
     */
    private function unboxCellInt(string $v): string
    {
        $this->rt->needsTagged = true;
        $u = $this->ssa->allocReg();
        $this->lastValue = $u;
        $this->lastValueType = 'i64';
        return '  ' . $u . ' = call i64 @__manticore_unbox_int(i64 ' . $v . ")\n";
    }

    /**
     * PHP `/` always evaluates to float. Coerce both operands to
     * double, fdiv. Integer floor division goes through `intdiv`
     * separately — not surfaced as a MIR node yet.
     */
    private function emitDiv(Div $n): string
    {
        $d = $n;
        if (self::numNode($d)) {
            return $this->emitNumBox($d);
        }
        if (self::numFloatOperand($d->left)) {
            $out = $this->emitNumDouble($d->left);
        } else {
            $out = $this->emitNodeFloatSink($d->left);
            $out .= $this->coerceDoubleOperand($d->left);
        }
        $l = $this->lastValue;
        if (self::numFloatOperand($d->right)) {
            $out .= $this->emitNumDouble($d->right);
        } else {
            $out .= $this->emitNodeFloatSink($d->right);
            $out .= $this->coerceDoubleOperand($d->right);
        }
        $r = $this->lastValue;
        if (!$this->isNonZeroConst($d->right)) {
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = fcmp oeq double ' . $r . ", 0.0\n";
            $out .= $this->emitThrowIf($z, 'DivisionByZeroError', 'Division by zero');
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = fdiv double ' . $l . ', ' . $r . "\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'double';
        return $out;
    }

    private function emitNeg(Neg $n): string
    {
        $neg = $n;
        if (self::numNode($neg)) {
            return $this->emitNumBox($neg);
        }
        // A numeric (int|float) cell is dynamic — negate as tagged `0 - $x` so a
        // float value keeps its float tag and the result stays a numeric cell.
        // The operand is ALREADY a boxed cell, so it is passed to tagged_sub
        // as-is (not re-boxed, which would double-tag).
        if ($neg->operand->type->isNumericCell()) {
            $this->rt->needsTaggedArith = true;
            $this->rt->needsTagged = true;
            $this->rt->needsTaggedToInt = true;
            $this->rt->needsStrtol = true;
            $this->rt->needsTaggedToFloat = true;
            $this->rt->needsStrtod = true;
            $out = $this->emitNode($neg->operand);
            $out .= $this->coerceToI64();
            $xc = $this->lastValue;
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . " = call i64 @__manticore_box_int(i64 0)\n";
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call i64 @__manticore_tagged_sub(i64 ' . $z
                  . ', i64 ' . $xc . ")\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            // The helper re-boxes on every path.
            $this->markCellBoxed($reg);
            return $out;
        }
        $out = $this->emitNode($neg->operand);
        // Float negation needs fneg, not integer `sub i64 0, x` (the
        // operand carries a double — e.g. `-PHP_FLOAT_MAX`).
        if ($this->lastValueType === 'double' || $neg->operand->type->kind === Type::KIND_FLOAT) {
            $out .= $this->coerceTo('double');
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = fneg double ' . $this->lastValue . "\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'double';
            return $out;
        }
        // Unbox a cell operand (and numeric-coerce a string) BEFORE the integer
        // negate — negating the raw NaN-boxed bits of `-$x` on a mixed/untyped
        // param produced garbage. Mirrors {@see coerceArithOperand}.
        $out .= $this->coerceArithOperand($neg->operand, false);
        return $out . $this->emitCheckedInt('sub', '0', $this->lastValue, false);
    }

    private function emitNot(Not_ $n): string
    {
        $out = $this->emitCondVal($n->operand);
        $val = $this->lastValue;
        $cmpReg = $this->ssa->allocReg();
        $out .= '  ' . $cmpReg . ' = icmp eq i64 ' . $val . ", 0\n";
        $extReg = $this->ssa->allocReg();
        $out .= '  ' . $extReg . ' = zext i1 ' . $cmpReg . " to i64\n";
        $this->lastValue = $extReg;
        return $out;
    }

    private function emitBitOp(\Compile\Mir\BitOp $n): string
    {
        $b = $n;
        $tk = $b->type->kind;
        if ($tk === Type::KIND_STRING || $tk === Type::KIND_CELL) {
            $code = $b->op === 'and' ? 0 : ($b->op === 'or' ? 1 : 2);
            return $this->emitStrBitop($b->left, $b->right, $code, $tk === Type::KIND_CELL);
        }
        // Unbox a CELL operand (and numeric-coerce a string) BEFORE the bitwise
        // op, exactly as {@see emitNeg} does. coerceToI64 alone hands the raw
        // NaN-boxed carrier to `or`/`shl`, which is a silent wrong answer: an
        // int read out of an ERASED array element added correctly and OR-ed to
        // garbage, because `+` went through coerceArithOperand and this did not.
        $out = $this->emitNode($b->left);
        $out .= $this->coerceArithOperand($b->left, false);
        $l = $this->lastValue;
        $out .= $this->emitNode($b->right);
        $out .= $this->coerceArithOperand($b->right, false);
        $r = $this->lastValue;
        // PHP `>>` is an arithmetic (sign-extending) shift → ashr.
        $op = $b->op;
        $ll = 'and';
        if ($op === 'shl')      { $ll = 'shl'; }
        elseif ($op === 'shr')  { $ll = 'ashr'; }
        elseif ($op === 'or')   { $ll = 'or'; }
        elseif ($op === 'xor')  { $ll = 'xor'; }
        if ($ll === 'shl' || $ll === 'ashr') {
            return $out . $this->emitShift($ll, $l, $r, $b->right);
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = ' . $ll . ' i64 ' . $l . ', ' . $r . "\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * PHP `<<` / `>>`: a negative count throws ArithmeticError; a count of 64 or
     * more shifts every bit out (0, or -1 for `>>` of a negative) — LLVM's
     * shift by >= the width is poison.
     */
    private function emitShift(string $ll, string $l, string $r, Node $right): string
    {
        $out = '';
        $known = $right->kind === Node::KIND_INT_CONST && $right->value >= 0 && $right->value < 64;
        if ($known) {
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = ' . $ll . ' i64 ' . $l . ', ' . $r . "\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return $out;
        }
        $neg = $this->ssa->allocReg();
        $out .= '  ' . $neg . ' = icmp slt i64 ' . $r . ", 0\n";
        $out .= $this->emitThrowIf($neg, 'ArithmeticError', 'Bit shift by negative number');
        $big = $this->ssa->allocReg();
        $out .= '  ' . $big . ' = icmp sgt i64 ' . $r . ", 63\n";
        $cnt = $this->ssa->allocReg();
        $out .= '  ' . $cnt . ' = select i1 ' . $big . ', i64 63, i64 ' . $r . "\n";
        $sh = $this->ssa->allocReg();
        $out .= '  ' . $sh . ' = ' . $ll . ' i64 ' . $l . ', ' . $cnt . "\n";
        $reg = $sh;
        if ($ll === 'shl') {
            // `ashr` by 63 already answers 0 / -1; `shl` must clear everything.
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = select i1 ' . $big . ', i64 0, i64 ' . $sh . "\n";
        }
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitBitNot(\Compile\Mir\BitNot_ $n): string
    {
        $tk = $n->type->kind;
        if ($tk === Type::KIND_STRING || $tk === Type::KIND_CELL) {
            return $this->emitStrBitop($n->operand, null, 3, $tk === Type::KIND_CELL);
        }
        $out = $this->emitNode($n->operand);
        $out .= $this->coerceArithOperand($n->operand, false);
        $val = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = xor i64 ' . $val . ", -1\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * Byte-wise `&` `|` `^` `~` ({@see \Compile\Mir\BitOp::mintsFresh}). A
     * STRING result: both operands are strings, `__mir_str_bitop` mints the
     * answer. A CELL result: an operand may hold a non-string at run time, so
     * both go in as cells and `__mir_cell_bitop` picks the string or the integer
     * op by tag. Either way the result is a fresh +1 and a fresh operand is
     * released here, as {@see emitConcatPair} does. `$right` null = `~`.
     */
    private function emitStrBitop(Node $left, ?Node $right, int $op, bool $cell): string
    {
        $this->rt->needsStrBitop = true;
        $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
        if (!$cell) {
            $out = $this->emitNode($left);
            $out .= $this->coerceToStr($left);
            $l = $this->lastValue;
            $r = $l;
            if ($right !== null) {
                $out .= $this->emitNode($right);
                $out .= $this->coerceToStr($right);
                $r = $this->lastValue;
            }
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call ptr @__mir_str_bitop(ptr ' . $l . ', ptr ' . $r
                  . ', i64 ' . (string)$op . ")\n";
            $out .= $this->concatTempRelease($left, $l);
            if ($right !== null) { $out .= $this->concatTempRelease($right, $r); }
            $this->lastValue = $reg;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $this->rt->needsCellBitop = true;
        $this->rt->needsTagged = true;
        $this->rt->needsTaggedToInt = true;
        $this->rt->needsStrtol = true;
        $out = $this->emitBitCellOperand($left);
        $l = $this->lastValue;
        $lp = $this->bitCellPtr;
        $r = $l;
        $rp = '';
        if ($right !== null) {
            $out .= $this->emitBitCellOperand($right);
            $r = $this->lastValue;
            $rp = $this->bitCellPtr;
        }
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = call i64 @__mir_cell_bitop(i64 ' . $l . ', i64 ' . $r
              . ', i64 ' . (string)$op . ")\n";
        $out .= $this->bitCellOperandRelease($left, $l, $lp);
        if ($right !== null) { $out .= $this->bitCellOperandRelease($right, $r, $rp); }
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        $this->markCellBoxed($reg);
        return $out;
    }

    /** The string ptr a STRING operand was boxed from, for its release; '' for a cell. */
    private string $bitCellPtr = '';

    /** Emit a `&|^~` operand as a cell: a cell as-is, a string boxed as a view. */
    private function emitBitCellOperand(Node $op): string
    {
        $this->bitCellPtr = '';
        $out = $this->emitNode($op);
        if ($op->type->kind === Type::KIND_STRING) {
            $out .= $this->coerceToPtr();
            $this->bitCellPtr = $this->lastValue;
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = call i64 @__manticore_box_ptr(ptr ' . $this->bitCellPtr . ")\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return $out;
        }
        return $out . $this->coerceToI64();
    }

    /** Release a fresh `&|^~` cell-path operand: the string temp, or the cell temp. */
    private function bitCellOperandRelease(Node $op, string $cell, string $ptr): string
    {
        if ($ptr !== '') { return $this->concatTempRelease($op, $ptr); }
        if ($this->isFreshCellTemp($op)) { return $this->rcReleaseReg($cell, 'cell'); }
        return '';
    }

    /** Box the current lastValue into a tagged cell chosen by its LLVM repr
     *  (double → box_float, ptr → box_ptr, else box_int). Used for an
     *  unknown-typed value whose static type can't pick the box but whose
     *  carrier repr can. lastValue ← the boxed i64. */
    private function boxLastByRepr(): string
    {
        if ($this->lastValueType === 'double') {
            $r = $this->ssa->allocReg();
            $out = '  ' . $r . ' = call i64 @__manticore_box_float(double ' . $this->lastValue . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            $this->markCellBoxed($this->lastValue);
            return $out;
        }
        if ($this->lastValueType === 'ptr') {
            $r = $this->ssa->allocReg();
            $out = '  ' . $r . ' = call i64 @__manticore_box_ptr(ptr ' . $this->lastValue . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            $this->markCellBoxed($this->lastValue);
            return $out;
        }
        $out = $this->coerceToI64();
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = call i64 @__manticore_box_int(i64 ' . $this->lastValue . ")\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        $this->markCellBoxed($this->lastValue);
        return $out;
    }

    /** `$arr[$k] ?? d` over a statically-typed array base: the shape that probes once. */
    private function coalesceFusable(Node $left): bool
    {
        if ($left->kind !== Node::KIND_ARRAY_ACCESS) { return false; }
        $bk = $left->array->type->kind;
        if ($bk === Type::KIND_STRING || $bk === Type::KIND_CELL || $bk === Type::KIND_UNKNOWN) { return false; }
        if ($bk === Type::KIND_OBJ) { return false; }
        return true;
    }

    /** {@see \Compile\Mir\ArrayAccess_::keyBeforeBase} */
    private function keyBeforeBase(Node $n): bool { return \Compile\Mir\ArrayAccess_::keyBeforeBase($n); }

    /**
     * Evaluate the base and key of `$a[$k] ?? d` ONCE, probe once, and leave
     * `present` (i64 0|1) in lastValue and the operands in {@see $coalescePre}
     * for {@see emitArrayAccessUnified}. The found word is a BORROW of the
     * element, like the one a plain `$a[$k]` read takes, so the left arm keeps
     * the retain path of its ordinary read ({@see armRetainPreBox}).
     */
    private function emitCoalesceArrayLookup(\Compile\Mir\ArrayAccess_ $aa): string
    {
        $keyIsCell = $this->keyRidesCellChannel($aa->index);
        $keyIsString = $aa->index->type->kind === Type::KIND_STRING
            || $aa->index->kind === Node::KIND_STRING_CONST;
        // The key before a plain variable base, as php fetches it ({@see emitIssetTarget}).
        $keyFirst = $this->keyBeforeBase($aa->array);
        $out = '';
        if ($keyFirst) {
            $out .= $this->emitNode($aa->index);
            $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
            $key = $this->lastValue;
        }
        $out .= $this->emitNode($aa->array);
        $out .= $this->arrayBaseToPtr($aa->array->type);
        $arr = $this->lastValue;
        if (!$keyFirst) {
            $out .= $this->emitNode($aa->index);
            $out .= $keyIsString ? $this->coerceToPtr() : $this->coerceToI64();
            $key = $this->lastValue;
        }
        $out .= $this->emitLookupWord($arr, $key, $keyIsCell, $keyIsString, $aa->index);
        $word = $this->lastValue;
        $out .= $this->lookupPresent($aa, $word);
        $this->coalescePre = ['node' => $aa, 'arr' => $arr, 'key' => $key, 'word' => $word];
        return $out;
    }

    private string $peReg = '';
    private string $peType = '';
    private string $peRel = '';
    private string $peFlavor = '';
    private string $peRelKey = '';
    /** @var array<string, mixed> */
    private array $peBase = [];

    private function popPreEval(int $mark): void
    {
        while (\count($this->preEvalNodes) > $mark) {
            \array_pop($this->preEvalNodes);
            \array_pop($this->preEvalRegs);
            \array_pop($this->preEvalTypes);
        }
    }

    /** Evaluate a `??` key into a register for {@see $preEvalNodes}; the release of a fresh temp goes to {@see $peRel}. */
    private function preEvalKey(Node $idx, bool $keyIsCell, bool $keyIsString): string
    {
        $out = $this->emitNode($idx);
        if ($keyIsString) { $out .= $this->coerceToPtr(); }
        elseif ($keyIsCell) { $out .= $this->coerceToI64(); }
        $this->peReg = $this->lastValue;
        $this->peType = $this->lastValueType;
        $this->peRel = ($keyIsCell || $keyIsString) ? $this->keyTempRelease($idx, $this->lastValue, $keyIsCell) : '';
        return $out;
    }

    private function preEvalBase(Node $base, bool $isStr): string
    {
        if ($isStr) {
            $out = $this->emitStrOffsetBase($base);
            $out .= $this->coerceToPtr();
            $this->peReg = $this->lastValue;
            $this->peType = 'ptr';
            $this->peRel = $this->freeStrTemp($base, $this->lastValue);
            $this->peFlavor = '';
            return $out;
        }
        $out = $this->emitNode($base);
        $out .= $this->coerceToI64();
        $this->peReg = $this->lastValue;
        $this->peType = 'i64';
        $this->peFlavor = $this->freshRcArgFlavor($base);
        $this->peRel = '';
        return $out;
    }

    /**
     * The base temp release of a pre-evaluated `??`, generated afresh per arm (the
     * helper allocates registers, so one text cannot serve two arms).
     * @param array<string, mixed> $b
     */
    private function peBaseRelease(array $b, bool $found): string
    {
        if ($found && !$b['independent']) { return ''; }
        if ($b['text'] !== '') { return $b['text']; }
        if ($b['flavor'] !== '') { return $this->rcReleaseReg($b['reg'], $b['flavor']); }
        return '';
    }

    /**
     * `$base[$key] ?? d` over a string, an ArrayAccess object or an erased base:
     * evaluate the base and the key once, php's way round (the key first when the
     * base is a plain variable), register both for {@see emitNode}, and leave the
     * temp releases in {@see $peRelKey} / {@see $peBase}.
     * The found arm gives the base back only where the read result cannot borrow
     * from it (a string char and an offsetGet result are independent; an erased
     * array element is not, so a non-scalar result keeps the old leak-not-free).
     */
    private function emitCoalescePreEval(\Compile\Mir\ArrayAccess_ $aa): string
    {
        $base = $aa->array;
        $bk = $base->type->kind;
        $isStr = $bk === Type::KIND_STRING;
        $keyIsCell = $this->keyRidesCellChannel($aa->index);
        $keyIsString = $aa->index->type->kind === Type::KIND_STRING
            || $aa->index->kind === Node::KIND_STRING_CONST;
        $out = '';
        $kReg = ''; $kType = ''; $kRel = '';
        $bReg = ''; $bType = ''; $bRel = ''; $bFlavor = '';
        if ($this->keyBeforeBase($base)) {
            $out .= $this->preEvalKey($aa->index, $keyIsCell, $keyIsString);
            $kReg = $this->peReg; $kType = $this->peType; $kRel = $this->peRel;
            $out .= $this->preEvalBase($base, $isStr);
            $bReg = $this->peReg; $bType = $this->peType; $bRel = $this->peRel; $bFlavor = $this->peFlavor;
        } else {
            $out .= $this->preEvalBase($base, $isStr);
            $bReg = $this->peReg; $bType = $this->peType; $bRel = $this->peRel; $bFlavor = $this->peFlavor;
            $out .= $this->preEvalKey($aa->index, $keyIsCell, $keyIsString);
            $kReg = $this->peReg; $kType = $this->peType; $kRel = $this->peRel;
        }
        $this->preEvalNodes[] = $base;
        $this->preEvalRegs[] = $bReg;
        $this->preEvalTypes[] = $bType;
        $this->preEvalNodes[] = $aa->index;
        $this->preEvalRegs[] = $kReg;
        $this->preEvalTypes[] = $kType;
        $rk = $aa->type->kind;
        $independent = $isStr || $bk === Type::KIND_OBJ
            || $rk === Type::KIND_INT || $rk === Type::KIND_FLOAT || $rk === Type::KIND_BOOL;
        $this->peRelKey = $kRel;
        $this->peBase = ['text' => $bRel, 'flavor' => $bFlavor, 'reg' => $bReg, 'independent' => $independent];
        return $out;
    }

    /**
     * The right arm of a fused `??`: no element was read, so give back the key and base temps.
     * @param array{node: ArrayAccess_, arr: string, key: string, word: string} $pre
     */
    private function coalesceMissRelease(Node $left, array $pre): string
    {
        $out = '';
        $ki = $left->index;
        $keyIsCell = $this->keyRidesCellChannel($ki);
        $keyIsString = $ki->type->kind === Type::KIND_STRING || $ki->kind === Node::KIND_STRING_CONST;
        if ($keyIsCell || $keyIsString) {
            $out .= $this->keyTempRelease($ki, $pre['key'], $keyIsCell);
        }
        return $out . $this->baseTempRelease($left->array, $pre['arr'], true, Type::int_());
    }
    private function emitNullCoalesce(NullCoalesce_ $n): string
    {
        // `$ghost->p ?? d` answers for the initialized object.
        $l = $n->left;
        if ($this->lazyHolders !== [] && $l->kind === Node::KIND_PROPERTY_ACCESS
            && $l->object->kind === Node::KIND_LOAD_LOCAL && $l->object->type->kind === Type::KIND_OBJ) {
            $h = $this->slotHolder($l->object, $l->property);
            if ($h !== null && $h->initChecked($l->property)) {
                $pre = $this->emitNode($l->object) . $this->coerceToPtr();
                $pre .= $this->emitLazyStoreGate($this->lastValue, $h, $l->property,
                    $this->propertyOffsetOrNull($l->object, $l->property) ?? -1, '');
                return $pre . $this->emitNullCoalesceBody($n);
            }
        }
        return $this->emitNullCoalesceBody($n);
    }

    private function coalesceAsksIsset(\Compile\Mir\PropertyAccess_ $pa): bool
    {
        $cls = $pa->object->type->class ?? '';
        if ($cls !== '' && isset($this->classes[$cls])) {
            return $this->classes[$cls]->propertyOffset($pa->property) === -1
                && $this->resolveMethodClass($cls, '__isset') !== '';
        }
        return $this->magicPropHolders($pa->property, '__isset') !== [];
    }

    /** The default wins when `__isset` says no AND when the value read after a yes is null. */
    private function emitMagicCoalesce(NullCoalesce_ $n, \Compile\Mir\PropertyAccess_ $pa): string
    {
        $wantCell = $n->type->kind === Type::KIND_CELL;
        $res = $this->ssa->allocReg();
        $out = '  ' . $res . " = alloca i64\n";
        // the receiver once: the isset probe and the read both consume it
        $mark = \count($this->preEvalNodes);
        $out .= $this->preEvalBase($pa->object, false);
        $base = ['text' => $this->peRel, 'flavor' => $this->peFlavor, 'reg' => $this->peReg, 'independent' => true];
        $this->preEvalNodes[] = $pa->object;
        $this->preEvalRegs[] = $this->peReg;
        $this->preEvalTypes[] = $this->peType;
        // `$this->gone->p ?? d`: a null receiver is asked nothing
        $z = $this->ssa->allocReg();
        $b = $this->ssa->allocReg();
        $gone = $this->ssa->allocReg();
        $probe = $this->ssa->allocLabel('mc.probe');
        $out .= '  ' . $z . ' = icmp eq i64 ' . $base['reg'] . ", 0\n";
        $out .= '  ' . $b . ' = icmp eq i64 ' . $base['reg'] . ", -3659174697238528\n";
        $out .= '  ' . $gone . ' = or i1 ' . $z . ', ' . $b . "\n";
        $useR = $this->ssa->allocLabel('mc.right');
        $out .= '  br i1 ' . $gone . ', label %' . $useR . ', label %' . $probe . "\n" . $probe . ":\n";
        $out .= $this->emitIssetTarget($pa);
        $set = $this->ssa->allocReg();
        $out .= '  ' . $set . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
        $useL = $this->ssa->allocLabel('mc.left');
        $end  = $this->ssa->allocLabel('mc.end');
        $out .= '  br i1 ' . $set . ', label %' . $useL . ', label %' . $useR . "\n" . $useL . ":\n";
        $this->propQuietRead = $pa;
        $out .= $this->emitNode($pa);
        $this->popPreEval($mark);
        $val = $this->lastValue;
        $valType = $this->lastValueType;
        $out .= $this->coerceToI64();
        $nz = $this->ssa->allocReg();
        $nn = $this->ssa->allocReg();
        $ok = $this->ssa->allocReg();
        $out .= '  ' . $nz . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
        $out .= '  ' . $nn . ' = icmp ne i64 ' . $this->lastValue . ", -3659174697238528\n";
        $out .= '  ' . $ok . ' = and i1 ' . $nz . ', ' . $nn . "\n";
        // a raw int/float/bool is never null, and its zero is a value
        $k = $pa->type->kind;
        $store = $this->ssa->allocLabel('mc.store');
        if ($k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL) {
            $out .= '  br label %' . $store . "\n";
        } else {
            $out .= '  br i1 ' . $ok . ', label %' . $store . ', label %' . $useR . "\n";
        }
        $out .= $store . ":\n";
        $this->lastValue = $val;
        $this->lastValueType = $valType;
        foreach ([$pa, $n->right] as $arm) {
            if ($arm !== $pa) {
                $out .= $useR . ":\n";
                $out .= $this->emitNode($arm);
            }
            if ($wantCell) {
                $out .= $this->armRetainPreBox($n, $arm);
                $out .= $this->boxToCell($arm->type, $arm);
            } else {
                $out .= $this->armCoerce($n, $arm);
            }
            $v = $this->lastValue;
            $out .= $this->armRetainPostBox($n, $arm, $v);
            $out .= '  store i64 ' . $v . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $end . "\n";
        }
        $out .= $end . ":\n" . $this->peBaseRelease($base, false);
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        return $out . $this->coalesceFloatResult($n, $wantCell);
    }
    private function emitNullCoalesceBody(NullCoalesce_ $n): string
    {
        $nc = $n;
        // php 8.6 `??` over an overloaded property: `__isset` first, the read only when it says yes.
        if ($nc->left->kind === Node::KIND_PROPERTY_ACCESS && $this->coalesceAsksIsset($nc->left)) {
            return $this->emitMagicCoalesce($nc, $nc->left);
        }
        if ($nc->left->kind === Node::KIND_DYN_PROP) { $this->dynQuietRead = $nc->left; }
        if ($nc->left->kind === Node::KIND_PROPERTY_ACCESS) {
            $this->propQuietRead = $nc->left;
            $lpa = $nc->left;
            if ($lpa->object->kind === Node::KIND_PROPERTY_ACCESS
                && $lpa->object->type->kind === Type::KIND_OBJ) {
                $chained = $this->emitCoalesceChain($nc, $n->type);
                if ($chained !== null) { return $chained; }
            }
        }
        // An array/assoc access can be ABSENT (PHP: missing key/index →
        // null → use the default). Decide by key/index PRESENCE, not by
        // the value: the int short-circuit below would otherwise drop the
        // default entirely, and an int-valued assoc reads a missing key as
        // 0 — indistinguishable from a present 0 by a value-null check.
        if ($nc->left->kind === Node::KIND_ARRAY_ACCESS) {
            // A cell result (a `mixed`-element array — e.g. ArrayAccess offsetGet)
            // must store BOTH arms as cells: the left rides a cell already (the
            // cell-element read), the right (a raw scalar default) is boxed, so a
            // downstream `mixed` return / var_dump reads a uniform tagged value
            // instead of re-boxing the cell arm (the double-box masked by the
            // 48-bit truncation).
            $wantCell = $n->type->kind === Type::KIND_CELL;
            $res = $this->ssa->allocReg();
            $out = '  ' . $res . " = alloca i64\n";
            $fused = $this->coalesceFusable($nc->left);
            $peMark = 0;
            $peRelKey = '';
            $peBase = [];
            // `$s[$k] ?? d` on a STRING is not isset: php throws for an array /
            // object key and warns on `"1x"` ({@see EmitLlvmArrays::coerceStrOffset}).
            $lft = $nc->left;
            $this->strOffsetCoalesce = $lft instanceof \Compile\Mir\ArrayAccess_
                && $lft->array->type->kind === Type::KIND_STRING;
            if ($fused) {
                // One probe, base and key evaluated once: the left arm reads the
                // word it found, the right arm gives the temps back.
                $out .= $this->emitCoalesceArrayLookup($nc->left);
                $pre = $this->coalescePre;
                $present = $this->lastValue;
            } else {
                // A string / ArrayAccess / erased base: the presence test and the
                // read are emitted by different paths, so evaluate the operands
                // ONCE into registers both consume ({@see $preEvalNodes}).
                $peMark = \count($this->preEvalNodes);
                $out .= $this->emitCoalescePreEval($nc->left);
                $peRelKey = $this->peRelKey;
                $peBase = $this->peBase;
                $out .= $this->emitIssetTarget($nc->left);
                $pre = null;
                $present = $this->lastValue;
            }
            $this->strOffsetCoalesce = false;
            $bit = $this->ssa->allocReg();
            $out .= '  ' . $bit . ' = icmp ne i64 ' . $present . ", 0\n";
            $useL = $this->ssa->allocLabel('nc.left');
            $useR = $this->ssa->allocLabel('nc.right');
            $end  = $this->ssa->allocLabel('nc.end');
            $out .= '  br i1 ' . $bit . ', label %' . $useL . ', label %' . $useR . "\n";
            $out .= $useL . ":\n";
            $this->coalescePre = $pre;
            $out .= $this->emitNode($nc->left);
            $this->coalescePre = null;
            if (!$fused) {
                $this->popPreEval($peMark);
                $out .= $peRelKey . $this->peBaseRelease($peBase, true);
            }
            if ($wantCell) {
                $out .= $this->armRetainPreBox($n, $nc->left);
                // The arm NODE goes with the type: a concrete-element array is
                // REBUILT here, and without it {@see cellifySourceFlavor} cannot
                // tell an owned producer from a borrow, so the source of the
                // rebuild was dropped on the floor — `count($m ?? mk())` leaked
                // the whole assoc `mk()` returned, once per call.
                $out .= $this->boxToCell($nc->left->type, $nc->left);
            } else {
                $out .= $this->armCoerce($n, $nc->left);
            }
            $leftVal = $this->lastValue;
            $out .= $this->armRetainPostBox($n, $nc->left, $leftVal);
            $out .= '  store i64 ' . $leftVal . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $end . "\n";
            $out .= $useR . ":\n";
            if ($pre !== null) { $out .= $this->coalesceMissRelease($nc->left, $pre); }
            if (!$fused) { $out .= $peRelKey . $this->peBaseRelease($peBase, false); }
            $litMark = \count($this->litElemDropRegs);
            $out .= $this->emitNode($nc->right);
            $this->dropArmLitElems($litMark);
            if ($wantCell) {
                $out .= $this->armRetainPreBox($n, $nc->right);
                $out .= $this->boxToCell($nc->right->type, $nc->right);
            } else {
                $out .= $this->armCoerce($n, $nc->right);
            }
            $rightVal = $this->lastValue;
            $out .= $this->armRetainPostBox($n, $nc->right, $rightVal);
            $out .= '  store i64 ' . $rightVal . ', ptr ' . $res . "\n";
            $out .= '  br label %' . $end . "\n";
            $out .= $end . ":\n";
            $loaded = $this->ssa->allocReg();
            $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
            if ($wantCell) { $this->joinCellProvenance([$leftVal, $rightVal], $loaded); }
            $this->lastValue = $loaded;
            $this->lastValueType = 'i64';
            return $out . $this->coalesceFloatResult($n, $wantCell);
        }
        $lk = $nc->left->type->kind;
        if ($lk === Type::KIND_NULL) {
            // The left is statically null, so the RIGHT is the only arm that
            // ever runs — it still owes the +1 the contract promises.
            $out = $this->emitNode($nc->right);
            return $out . $this->armRetainLast($n, $nc->right);
        }
        // `$o->p ?? d` on a typed property php may leave uninitialized: the
        // default also wins while the property was never written.
        $initHolder = null;
        if ($nc->left->kind === Node::KIND_PROPERTY_ACCESS
            && $nc->left->object->kind === Node::KIND_LOAD_LOCAL
            && $nc->left->object->type->kind === Type::KIND_OBJ) {
            $ih = $this->slotHolder($nc->left->object, $nc->left->property);
            if ($ih !== null && $ih->initChecked($nc->left->property)
                && $this->propertyOffsetOrNull($nc->left->object, $nc->left->property) !== null) {
                $initHolder = $ih;
            }
        }
        if (($lk === Type::KIND_INT || $lk === Type::KIND_FLOAT || $lk === Type::KIND_BOOL) && $initHolder === null) {
            // A raw int/float/bool is never null, so the left always wins. But if
            // the node is typed a CELL (the fallback carries a different repr,
            // e.g. `$obj->intProp ?? "str"`), the consumer expects a tagged value
            // — box the left, or var_dump reads the raw int as a float.
            $out = $this->emitNode($nc->left);
            if ($n->type->kind === Type::KIND_CELL) {
                $out .= $this->boxToCell($nc->left->type);
            }
            return $out;
        }
        // Runtime: use left when it isn't null. A null POINTER is 0
        // (string/obj/array), a null SCALAR is the boxed-NULL sentinel (a
        // nullable `?int`/`?float`/`?bool` rides a numeric cell) — reject both.
        // The raw int/float/bool cases returned above, so box_null can't collide.
        $res = $this->ssa->allocReg();
        $out = '  ' . $res . " = alloca i64\n";
        $out .= $this->emitNode($nc->left);
        $out .= $this->coerceToI64();
        $lv = $this->lastValue;
        $nz = $this->ssa->allocReg();
        $out .= '  ' . $nz . ' = icmp ne i64 ' . $lv . ", 0\n";
        $nnul = $this->ssa->allocReg();
        $out .= '  ' . $nnul . ' = icmp ne i64 ' . $lv . ", -3659174697238528\n";
        $bit = $this->ssa->allocReg();
        $out .= '  ' . $bit . ' = and i1 ' . $nz . ', ' . $nnul . "\n";
        if ($initHolder !== null) {
            // The receiver is a plain local, read again for its pointer; the
            // property read above already threw for a null one.
            $lpa = $nc->left;
            $out .= $this->emitNode($lpa->object);
            $out .= $this->coerceToPtr();
            $ini = $this->emitInitTest($this->lastValue, $initHolder, $lpa->property,
                (int)$this->propertyOffsetOrNull($lpa->object, $lpa->property), '', $out);
            if ($ini !== '') {
                if ($lk === Type::KIND_INT || $lk === Type::KIND_FLOAT || $lk === Type::KIND_BOOL) {
                    $bit = $ini;
                } else {
                    $b2 = $this->ssa->allocReg();
                    $out .= '  ' . $b2 . ' = and i1 ' . $bit . ', ' . $ini . "\n";
                    $bit = $b2;
                }
            }
        }
        // A cell result (arms of differing repr) boxes BOTH arms so a consumer
        // (echo / var_dump) dispatches on the arm actually taken.
        $wantCell = $n->type->kind === Type::KIND_CELL;
        $useL = $this->ssa->allocLabel('nc.left');
        $useR = $this->ssa->allocLabel('nc.right');
        $end  = $this->ssa->allocLabel('nc.end');
        $out .= '  br i1 ' . $bit . ', label %' . $useL . ', label %' . $useR . "\n";
        $out .= $useL . ":\n";
        if ($wantCell) {
            $this->lastValue = $lv;
            $this->lastValueType = 'i64';
            $out .= $this->armRetainPreBox($n, $nc->left);
            $out .= $this->boxToCell($nc->left->type);
            $leftVal = $this->lastValue;
            $out .= $this->armRetainPostBox($n, $nc->left, $leftVal);
            $out .= '  store i64 ' . $leftVal . ', ptr ' . $res . "\n";
        } else {
            $this->lastValue = $lv;
            $this->lastValueType = 'i64';
            $out .= $this->armCoerce($n, $nc->left);
            $leftVal = $this->lastValue;
            $out .= $this->armRetainPostBox($n, $nc->left, $leftVal);
            $out .= '  store i64 ' . $leftVal . ', ptr ' . $res . "\n";
        }
        $out .= '  br label %' . $end . "\n";
        $out .= $useR . ":\n";
        $litMark = \count($this->litElemDropRegs);
        $out .= $this->emitNode($nc->right);
        $this->dropArmLitElems($litMark);
        if ($wantCell) {
            $out .= $this->armRetainPreBox($n, $nc->right);
            $out .= $this->boxToCell($nc->right->type, $nc->right);
        } else {
            $out .= $this->armCoerce($n, $nc->right);
        }
        $rightVal = $this->lastValue;
        $out .= $this->armRetainPostBox($n, $nc->right, $rightVal);
        $out .= '  store i64 ' . $rightVal . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $end . "\n";
        $out .= $end . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        if ($wantCell) { $this->joinCellProvenance([$leftVal, $rightVal], $loaded); }
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        return $out . $this->coalesceFloatResult($n, $wantCell);
    }

    /** The fused property-chain `??`, or null when the leaf property is not a declared slot (an interface-typed receiver). */
    private function emitCoalesceChain(NullCoalesce_ $nc, Type $resultType): ?string
    {
        $chain = [];
        $node = $nc->left;
        while ($node->kind === Node::KIND_PROPERTY_ACCESS) {
            $pa = $node;
            $rc = $pa->object->type->class ?? '';
            if ($pa->object->type->kind === Type::KIND_OBJ && $rc !== ''
                && isset($this->classes[$rc]) && !isset($this->enums[$rc])
                && !$this->classes[$rc]->usesBag()
                && $this->classes[$rc]->propertyOffset($pa->property) >= 0
                && !isset($this->classes[$rc]->propHooks[$pa->property])) {
                $chain[] = $pa;
                $node = $pa->object;
            } else {
                break;
            }
        }
        $hops = \count($chain);
        if ($hops === 0) { return null; }
        $leafPa = $chain[0];
        if ($leafPa->kind !== Node::KIND_PROPERTY_ACCESS) {
            throw new \RuntimeException('emitCoalesceChain: non-property leaf');
        }
        $leafCls = $leafPa->object->type->class ?? '';
        $leafType = ($leafCls !== '' && isset($this->classes[$leafCls]))
            ? ($this->classes[$leafCls]->propertyTypes[$leafPa->property] ?? Type::unknown())
            : Type::unknown();
        $wantCell = $resultType->kind === Type::KIND_CELL;
        $res = $this->ssa->allocReg();
        $out = '  ' . $res . " = alloca i64\n";
        $useR = $this->ssa->allocLabel('ncc.right');
        $keep = $this->ssa->allocLabel('ncc.keep');
        $end  = $this->ssa->allocLabel('ncc.end');
        $out .= $this->emitNode($node);
        $out .= $this->coerceToI64();
        $cur = $this->lastValue;
        for ($i = $hops - 1; $i >= 0; $i = $i - 1) {
            $hop = $chain[$i];
            if ($hop->kind !== Node::KIND_PROPERTY_ACCESS) {
                throw new \RuntimeException('emitCoalesceChain: non-property hop');
            }
            $hoff = $this->propertyOffset($hop->object, $hop->property);
            $z0 = $this->ssa->allocReg();
            $out .= '  ' . $z0 . ' = icmp eq i64 ' . $cur . ", 0\n";
            $cont = $this->ssa->allocLabel('ncc.hop');
            $out .= '  br i1 ' . $z0 . ', label %' . $useR . ', label %' . $cont . "\n";
            $out .= $cont . ":\n";
            $op = $this->ssa->allocReg();
            $out .= '  ' . $op . ' = inttoptr i64 ' . $cur . " to ptr\n";
            // An uninitialized typed property is not set: take the default.
            $ch = $this->slotHolder($hop->object, $hop->property);
            if ($ch !== null && $ch->initChecked($hop->property)) {
                $ini = $this->emitInitTest($op, $ch, $hop->property, $hoff, '', $out);
                if ($ini !== '') {
                    $hin = $this->ssa->allocLabel('ncc.init');
                    $out .= '  br i1 ' . $ini . ', label %' . $hin . ', label %' . $useR . "\n" . $hin . ":\n";
                }
            }
            $fp = $this->ssa->allocReg();
            $out .= '  ' . $fp . ' = getelementptr inbounds i8, ptr ' . $op . ', i64 ' . (string)$hoff . "\n";
            $nx = $this->ssa->allocReg();
            $out .= '  ' . $nx . ' = load i64, ptr ' . $fp . "\n";
            $cur = $nx;
        }
        // A present-but-NULL leaf value also takes the default: the null CELL,
        // and — for a pointer-shaped leaf (`?string`, `?Obj`, `?array`) — the
        // null POINTER. Missing the latter, `$n->type->class ?? ''` kept a null
        // `?string` as a zero-length non-string that `=== ''` rejected.
        $vn = $this->ssa->allocReg();
        $out .= '  ' . $vn . ' = icmp eq i64 ' . $cur . ", -3659174697238528\n";
        $lk = $leafType->kind;
        if ($lk === Type::KIND_STRING || $lk === Type::KIND_OBJ || $lk === Type::KIND_CLOSURE
            || $leafType->isArray()) {
            $vz = $this->ssa->allocReg();
            $out .= '  ' . $vz . ' = icmp eq i64 ' . $cur . ", 0\n";
            $vb = $this->ssa->allocReg();
            $out .= '  ' . $vb . ' = or i1 ' . $vn . ', ' . $vz . "\n";
            $vn = $vb;
        }
        $out .= '  br i1 ' . $vn . ', label %' . $useR . ', label %' . $keep . "\n" . $keep . ":\n";
        if ($wantCell) {
            $this->lastValue = $cur;
            $this->lastValueType = 'i64';
            $out .= $this->armRetainPreBox($nc, $leafPa);
            $out .= $this->boxRawValue($cur, $leafType);
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        } else {
            // The kept value is a raw property load — always a borrow.
            $this->lastValue = $cur;
            $this->lastValueType = 'i64';
            $out .= $this->armCoerce($nc, $leafPa);
            $kept = $this->lastValue;
            $out .= $this->armRetainPostBox($nc, $leafPa, $kept);
            $out .= '  store i64 ' . $kept . ', ptr ' . $res . "\n";
        }
        $out .= '  br label %' . $end . "\n";
        $out .= $useR . ":\n";
        $litMark = \count($this->litElemDropRegs);
        $out .= $this->emitNode($nc->right);
        $this->dropArmLitElems($litMark);
        if ($wantCell) {
            $out .= $this->armRetainPreBox($nc, $nc->right);
            $out .= $this->boxToCell($nc->right->type);
        } else {
            $out .= $this->armCoerce($nc, $nc->right);
        }
        $out .= $this->armRetainPostBox($nc, $nc->right, $this->lastValue);
        $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $end . "\n";
        $out .= $end . ":\n";
        $loaded = $this->ssa->allocReg();
        $out .= '  ' . $loaded . ' = load i64, ptr ' . $res . "\n";
        $this->lastValue = $loaded;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitInstanceof(Instanceof_ $n): string
    {
        $low = \strtolower($n->class);
        if ($low === 'closure') {
            return $this->emitClosureTest($n->operand);
        }
        // A Generator is a frame, not a class instance: no class id to match.
        // Statically one → non-null; erased → the frame probe. Iterator and
        // Traversable, which every generator is, add the probe to the class test
        // (an erased generator in `yield from`'s normaliser answered false).
        if ($low === 'generator') {
            $gt = $n->operand->type;
            if ($this->isGeneratorType($gt)) {
                $out = $this->emitNode($n->operand);
                $out .= $this->coerceToI64();
                $nz = $this->ssa->allocReg();
                $out .= '  ' . $nz . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
                $z = $this->ssa->allocReg();
                $out .= '  ' . $z . ' = zext i1 ' . $nz . " to i64\n";
                $this->lastValue = $z;
                $this->lastValueType = 'i64';
                return $out;
            }
            return $this->emitClassIdTest($n->operand, [], true);
        }
        // A statically typed enum value is a bare ordinal, with no object to read a class id from.
        $ot = $n->operand->type;
        if ($this->isEnumType($ot)) {
            $ed = $this->enums[$ot->class];
            $want = \strtolower(\ltrim($n->class, '\\'));
            $yes = \strtolower($ed->name) === $want || $want === 'unitenum'
                || ($want === 'backedenum' && $ed->backing !== '');
            $out = $this->emitNode($n->operand);
            $this->lastValue = $yes ? '1' : '0';
            $this->lastValueType = 'i64';
            return $out;
        }
        $genToo = $low === 'iterator' || $low === 'traversable';
        return $this->emitClassIdTest($n->operand, $this->instanceofMatchIds($n->class), $genToo);
    }

    /**
     * `$x instanceof Closure` → i64 0/1. A closure is no class instance: its
     * env's slot 0 is the code pointer, so the class-id test read a descriptor
     * out of machine code and answered false for every closure (symfony
     * OptionsResolver took each allowed-value callback for a literal). Every
     * closure env carries CLOSURE_TAG_MAGIC at `hash@-32` behind a plain rc at
     * -8; an object/array/struct/enum/ref instead has a 0x7E66 magic at -8, so
     * -32 is read only when -8 is not one, and a string's -32 is its hash.
     */
    private function emitClosureTest(Node $operand): string
    {
        $out = $this->emitNode($operand);
        $out .= $this->coerceToI64();
        return $out . $this->closureTestIr($this->lastValue, $operand->type);
    }

    /** {@see emitClosureTest} over an already emitted word `$v` of static type `$t`. */
    private function closureTestIr(string $v, Type $t): string
    {
        $out = '';
        $k = $t->kind;
        $cls = $t->class ?? '';
        $this->lastValueType = 'i64';
        // A literal closure's own type: an instance unless null. A call-site
        // shim of a callable LITERAL (`cb('strlen')`) is a string/array in php.
        if ($k === Type::KIND_OBJ && \str_starts_with($cls, '__closure_')) {
            if (isset($this->callableShims[$cls])) {
                $this->lastValue = '0';
                return $out;
            }
            $nz = $this->ssa->allocReg();
            $out .= '  ' . $nz . ' = icmp ne i64 ' . $v . ", 0\n";
            $z = $this->ssa->allocReg();
            $out .= '  ' . $z . ' = zext i1 ' . $nz . " to i64\n";
            $this->lastValue = $z;
            return $out;
        }
        // `closure` is also what a `callable` hint lowers to, and that slot
        // holds an invokable object raw — so it is tested like an erased one.
        $erased = $k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN || $k === Type::KIND_CLOSURE
            || ($k === Type::KIND_OBJ && \strtolower($cls) === 'closure');
        if (!$erased) {
            $this->lastValue = '0';
            return $out;
        }
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $slot . "\n";
        $pay = $this->ssa->allocReg();
        $out .= '  ' . $pay . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $pay . "\n";
        $isBox = $this->ssa->allocReg();
        $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $v . ", -4503599627370496\n";
        $boxL = $this->ssa->allocLabel('ic.box');
        $rawL = $this->ssa->allocLabel('ic.raw');
        $rawOkL = $this->ssa->allocLabel('ic.rawok');
        $chkL = $this->ssa->allocLabel('ic.chk');
        $envL = $this->ssa->allocLabel('ic.env');
        $doneL = $this->ssa->allocLabel('ic.done');
        $out .= '  br i1 ' . $isBox . ', label %' . $boxL . ', label %' . $rawL . "\n";
        $out .= $boxL . ":\n";
        $out .= $this->cellTagIr($v);
        $isObj = $this->ssa->allocReg();
        $out .= '  ' . $isObj . ' = icmp eq i64 ' . $this->cellTagReg . ", 8\n";
        $bp = $this->ssa->allocReg();
        $out .= '  ' . $bp . ' = and i64 ' . $v . ", 281474976710655\n";
        $bs = $this->ssa->allocReg();
        $out .= '  ' . $bs . ' = select i1 ' . $isObj . ', i64 ' . $bp . ", i64 0\n";
        $out .= '  store i64 ' . $bs . ', ptr ' . $pay . "\n";
        $out .= '  br label %' . $chkL . "\n";
        $out .= $rawL . ":\n";
        $out .= $this->plausiblePtrIr($v);
        $out .= '  br i1 ' . $this->plausiblePtrReg . ', label %' . $rawOkL . ', label %' . $chkL . "\n";
        $out .= $rawOkL . ":\n";
        $out .= '  store i64 ' . $v . ', ptr ' . $pay . "\n";
        $out .= '  br label %' . $chkL . "\n";
        $out .= $chkL . ":\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = load i64, ptr ' . $pay . "\n";
        $pz = $this->ssa->allocReg();
        $out .= '  ' . $pz . ' = icmp eq i64 ' . $p . ", 0\n";
        $hdrL = $this->ssa->allocLabel('ic.hdr');
        $out .= '  br i1 ' . $pz . ', label %' . $doneL . ', label %' . $hdrL . "\n";
        $out .= $hdrL . ":\n";
        $pp = $this->ssa->allocReg();
        $out .= '  ' . $pp . ' = inttoptr i64 ' . $p . " to ptr\n";
        $m8p = $this->ssa->allocReg();
        $out .= '  ' . $m8p . ' = getelementptr inbounds i8, ptr ' . $pp . ", i64 -8\n";
        $m8 = $this->ssa->allocReg();
        $out .= '  ' . $m8 . ' = load i64, ptr ' . $m8p . "\n";
        $hi = $this->ssa->allocReg();
        $out .= '  ' . $hi . ' = lshr i64 ' . $m8 . ", 48\n";
        $isMagic = $this->ssa->allocReg();
        $out .= '  ' . $isMagic . ' = icmp eq i64 ' . $hi . ', '
              . (string)(\Compile\MemoryAbi::CLOSURE_TAG_MAGIC >> 48) . "\n";
        $out .= '  br i1 ' . $isMagic . ', label %' . $doneL . ', label %' . $envL . "\n";
        $out .= $envL . ":\n";
        $m32p = $this->ssa->allocReg();
        $out .= '  ' . $m32p . ' = getelementptr inbounds i8, ptr ' . $pp . ', i64 '
              . (string)\Compile\MemoryAbi::STRING_HASH_OFFSET . "\n";
        $m32 = $this->ssa->allocReg();
        $out .= '  ' . $m32 . ' = load i64, ptr ' . $m32p . "\n";
        $m32m = $this->ssa->allocReg();
        $out .= '  ' . $m32m . ' = and i64 ' . $m32 . ', ' . (string)\Compile\MemoryAbi::CLOSURE_MAGIC_MASK . "\n";
        $isCl = $this->ssa->allocReg();
        $out .= '  ' . $isCl . ' = icmp eq i64 ' . $m32m . ', '
              . (string)\Compile\MemoryAbi::CLOSURE_TAG_MAGIC . "\n";
        $ce = $this->ssa->allocReg();
        $out .= '  ' . $ce . ' = zext i1 ' . $isCl . " to i64\n";
        $out .= '  store i64 ' . $ce . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $doneL . "\n";
        $out .= $doneL . ":\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * `$operand`'s runtime class id ∈ `$ids` → i64 0/1. The engine behind
     * `instanceof` AND behind {@see EmitLlvmBuiltins::biIsA}'s runtime-SUBJECT
     * path: neither one can ask the static type what class the value is (an
     * interface-typed slot has no ClassDef at all, an erased one has no class
     * name), so both read the descriptor at slot 0 and compare.
     *
     * @param int[] $ids the target's is-a id set ({@see instanceofMatchIds}),
     *                   already narrowed for `is_subclass_of`'s strictness
     */
    private function emitClassIdTest(Node $operand, array $ids, bool $genToo = false): string
    {
        $out = $this->emitNode($operand);
        $out .= $this->coerceToI64();
        $obj = $this->lastValue;
        $opk0 = $operand->type->kind;
        if ($genToo && ($opk0 === Type::KIND_CELL || $opk0 === Type::KIND_UNKNOWN)) {
            $out .= $this->untagCarrierIr($obj);
            $out .= $this->genFrameProbeIr($this->lastValue);
            $gen = $this->genFrameReg;
            if ($ids === []) {
                $gz = $this->ssa->allocReg();
                $out .= '  ' . $gz . ' = zext i1 ' . $gen . " to i64\n";
                $this->lastValue = $gz;
                $this->lastValueType = 'i64';
                return $out;
            }
            $out .= $this->classIdTestTail($operand, $ids, $obj);
            $cr = $this->lastValue;
            $ci = $this->ssa->allocReg();
            $out .= '  ' . $ci . ' = icmp ne i64 ' . $cr . ", 0\n";
            $or = $this->ssa->allocReg();
            $out .= '  ' . $or . ' = or i1 ' . $ci . ', ' . $gen . "\n";
            $oz = $this->ssa->allocReg();
            $out .= '  ' . $oz . ' = zext i1 ' . $or . " to i64\n";
            $this->lastValue = $oz;
            $this->lastValueType = 'i64';
            return $out;
        }
        return $out . $this->classIdTestTail($operand, $ids, $obj);
    }

    /** {@see emitClassIdTest} past the operand's evaluation: `$obj` is its i64 word.
     *  @param int[] $ids */
    private function classIdTestTail(Node $operand, array $ids, string $obj): string
    {
        $out = '';
        if ($ids === []) {
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return $out;
        }
        // A cell operand is an instance only when it's object-tagged (tag 8):
        // any other tag (int/string/null/array/...) → false. Guard the
        // class_id load behind the tag check (a non-object cell's payload is
        // not an object ptr) and unbox the payload before reading the id. A
        // result slot avoids a phi.
        // UNKNOWN takes the same path: an erased slot holds either a boxed cell
        // or a raw object pointer, and the raw fallthrough below inttoptr'd the
        // carrier whatever it was — `$row instanceof TableSeparator` over
        // symfony's rows read a class id out of an ARRAY cell's tag bits.
        $opk = $operand->type->kind;
        // A statically non-object operand is never an instance, and reading a
        // class id out of it is a wild load: `$s instanceof Sep` over a
        // monomorphised vec[string] element dereferenced the string's own bytes.
        if ($opk === Type::KIND_STRING || $opk === Type::KIND_INT
            || $opk === Type::KIND_FLOAT || $opk === Type::KIND_BOOL
            || $opk === Type::KIND_NULL || $operand->type->isArray()) {
            $this->lastValue = '0';
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($opk === Type::KIND_CELL || $opk === Type::KIND_UNKNOWN) {
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . " = alloca i64\n";
            $out .= '  store i64 0, ptr ' . $slot . "\n";
            $out .= $this->cellTagIr($obj);
            $tag = $this->cellTagReg;
            $isObj = $this->ssa->allocReg();
            $out .= '  ' . $isObj . ' = icmp eq i64 ' . $tag . ", 8\n";
            // Neither an UNKNOWN nor a CELL slot guarantees a BOXED value — that
            // is the standing repr gap: a `vec[cell]` param is routinely handed a
            // `vec[obj<C>]` whose elements ride RAW, and pure tag dispatch reads
            // such a pointer as tag 6 (an unboxed word IS a double under NaN
            // boxing) and answers false for every element. So classify at
            // runtime. A RAW carrier is only an object when the allocator says
            // so: `__mir_alloc_tagged` stamps RC_TAG_MAGIC at ptr-8 for objects,
            // an array carries ARRAY_TAG_MAGIC/ARENA there and a string its rc,
            // so the one load separates all three. Reading a class id out of
            // whatever a raw pointer happens to be is how a row of header STRINGS
            // reached `instanceof TableCell` and dereferenced an FNV hash.
            $useSlot = $this->ssa->allocReg();
            $out .= '  ' . $useSlot . " = alloca i64\n";
            $out .= '  store i64 0, ptr ' . $useSlot . "\n";
            $paySlot = $this->ssa->allocReg();
            $out .= '  ' . $paySlot . " = alloca i64\n";
            $out .= '  store i64 0, ptr ' . $paySlot . "\n";
            $isBox = $this->ssa->allocReg();
            $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $obj . ", -4503599627370496\n";
            $boxL = $this->ssa->allocLabel('io.box');
            $rawL = $this->ssa->allocLabel('io.raw');
            $chkL = $this->ssa->allocLabel('io.rawchk');
            $joinL = $this->ssa->allocLabel('io.class');
            $out .= '  br i1 ' . $isBox . ', label %' . $boxL . ', label %' . $rawL . "\n";
            $out .= $boxL . ":\n";
            $bx = $this->ssa->allocReg();
            $out .= '  ' . $bx . ' = zext i1 ' . $isObj . " to i64\n";
            $out .= '  store i64 ' . $bx . ', ptr ' . $useSlot . "\n";
            $bp = $this->ssa->allocReg();
            $out .= '  ' . $bp . ' = and i64 ' . $obj . ", 281474976710655\n";
            $out .= '  store i64 ' . $bp . ', ptr ' . $paySlot . "\n";
            $out .= '  br label %' . $joinL . "\n";
            $out .= $rawL . ":\n";
            $out .= $this->plausiblePtrIr($obj);
            $out .= '  br i1 ' . $this->plausiblePtrReg . ', label %' . $chkL
                  . ', label %' . $joinL . "\n";
            $out .= $chkL . ":\n";
            $rp = $this->ssa->allocReg();
            $out .= '  ' . $rp . ' = inttoptr i64 ' . $obj . " to ptr\n";
            $tp = $this->ssa->allocReg();
            $out .= '  ' . $tp . ' = getelementptr inbounds i8, ptr ' . $rp . ", i64 -8\n";
            $tw = $this->ssa->allocReg();
            $out .= '  ' . $tw . ' = load i64, ptr ' . $tp . "\n";
            // Two tags carry a class descriptor at +0: a normal object and an
            // enum-case singleton. A STRUCT deliberately does not (its +0 is
            // property slot 0), and neither does an array or a string.
            $isro = $this->ssa->allocReg();
            $out .= '  ' . $isro . ' = icmp eq i64 ' . $tw . ', '
                  . (string)\Compile\MemoryAbi::RC_TAG_MAGIC . "\n";
            $isre = $this->ssa->allocReg();
            $out .= '  ' . $isre . ' = icmp eq i64 ' . $tw . ', '
                  . (string)\Compile\MemoryAbi::ENUM_TAG_MAGIC . "\n";
            $ist = $this->ssa->allocReg();
            $out .= '  ' . $ist . ' = or i1 ' . $isro . ', ' . $isre . "\n";
            $ix = $this->ssa->allocReg();
            $out .= '  ' . $ix . ' = zext i1 ' . $ist . " to i64\n";
            $out .= '  store i64 ' . $ix . ', ptr ' . $useSlot . "\n";
            $out .= '  store i64 ' . $obj . ', ptr ' . $paySlot . "\n";
            $out .= '  br label %' . $joinL . "\n";
            $out .= $joinL . ":\n";
            $uv = $this->ssa->allocReg();
            $out .= '  ' . $uv . ' = load i64, ptr ' . $useSlot . "\n";
            $isObj = $this->ssa->allocReg();
            $out .= '  ' . $isObj . ' = icmp ne i64 ' . $uv . ", 0\n";
            $payload = $this->ssa->allocReg();
            $payIr = '  ' . $payload . ' = load i64, ptr ' . $paySlot . "\n";
            $objL = $this->ssa->allocLabel('io.obj');
            $doneL = $this->ssa->allocLabel('io.done');
            $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $doneL . "\n";
            $out .= $objL . ":\n";
            $out .= $payIr;
            $objpc = $this->ssa->allocReg();
            $out .= '  ' . $objpc . ' = inttoptr i64 ' . $payload . " to ptr\n";
            $out .= $this->emitLoadClassId($objpc);
            $out .= $this->emitClassIdMatch($this->classIdReg, $ids);
            $accc = $this->classIdMatchReg;
            $mext = $this->ssa->allocReg();
            $out .= '  ' . $mext . ' = zext i1 ' . $accc . " to i64\n";
            $out .= '  store i64 ' . $mext . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $doneL . "\n";
            $out .= $doneL . ":\n";
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = load i64, ptr ' . $slot . "\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return $out;
        }
        // A non-cell obj operand can be a null (0) pointer at runtime — an
        // obj-typed value from a plain-ternary null arm (`$c ? new P() : null`).
        // Reading the class id from a null ptr is a wild load (heap roulette
        // SIGSEGV); guard it — null is an instance of nothing. A result slot
        // avoids a phi (mirrors the cell path above).
        $slot = $this->ssa->allocReg();
        $out .= '  ' . $slot . " = alloca i64\n";
        $out .= '  store i64 0, ptr ' . $slot . "\n";
        $isNull = $this->ssa->allocReg();
        $out .= '  ' . $isNull . ' = icmp eq i64 ' . $obj . ", 0\n";
        $objL = $this->ssa->allocLabel('io.obj');
        $doneL = $this->ssa->allocLabel('io.done');
        $out .= '  br i1 ' . $isNull . ', label %' . $doneL . ', label %' . $objL . "\n";
        $out .= $objL . ":\n";
        $objp = $this->ssa->allocReg();
        $out .= '  ' . $objp . ' = inttoptr i64 ' . $obj . " to ptr\n";
        $out .= $this->emitLoadClassId($objp);
        $out .= $this->emitClassIdMatch($this->classIdReg, $ids);
        $mx = $this->ssa->allocReg();
        $out .= '  ' . $mx . ' = zext i1 ' . $this->classIdMatchReg . " to i64\n";
        $out .= '  store i64 ' . $mx . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $doneL . "\n";
        $out .= $doneL . ":\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = load i64, ptr ' . $slot . "\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'i64';
        return $out;
    }

    /**
     * The dynamic-property bag of an object whose class is only known at
     * runtime: dispatch on class_id, since every bag class puts its bag after
     * its OWN declared slots. Classes sharing stdClass's offset need no arm —
     * they fall into the default. lastValue ← the bag assoc ptr.
     */
    /**
     * ONE copy per module, CALLED — not spliced into every site. The body is
     * a class-id switch over every class whose bag sits at a non-default
     * offset, and it depends on nothing about the site but the object
     * pointer. Same shape as {@see EmitLlvmBuiltins::emitObjectVarsOfPtr}.
     *
     * The no-arm case stays inline: it is three instructions and no switch.
     */
    private function emitBagOfUnknownClass(string $objPtr): string
    {
        if ($this->bagOfClassArms() === []) { return $this->emitBagOfUnknownClassInline($objPtr); }
        $this->needsBagOfFn = true;
        $r = $this->ssa->allocReg();
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return '  ' . $r . ' = call ptr @' . $this->mirHelperSym('__mir_bag_of') . '(ptr ' . $objPtr . ")\n";
    }

    /**
     * The classes whose dynamic-property bag is NOT at the default offset.
     * @return \Compile\Mir\ClassDef[]
     */
    private function bagOfClassArms(): array
    {
        $std = $this->classes['stdClass'] ?? null;
        $defOff = $std === null ? 16 : $std->bagOffset();
        $arms = [];
        foreach ($this->classes as $cd) {
            if (!$cd->usesBag()) { continue; }
            if ($cd->bagOffset() === $defOff) { continue; }
            $arms[] = $cd;
        }
        return $arms;
    }

    /** The one shared body {@see emitBagOfUnknownClass} calls. */
    private function emitBagOfFn(): string
    {
        $this->ssa->reset();
        $body = $this->emitBagOfUnknownClassInline('%bagf.obj');
        return 'define linkonce_odr ptr @' . $this->mirHelperSym('__mir_bag_of') . "(ptr %bagf.obj) noinline {\nentry:\n"
            . $body . '  ret ptr ' . $this->lastValue . "\n}\n\n";
    }

    private function emitBagOfUnknownClassInline(string $objPtr): string
    {
        $std = $this->classes['stdClass'] ?? null;
        $defOff = $std === null ? 16 : $std->bagOffset();
        $arms = [];
        foreach ($this->classes as $cd) {
            if (!$cd->usesBag()) { continue; }
            if ($cd->bagOffset() === $defOff) { continue; }
            $arms[] = $cd;
        }
        $res = $this->ssa->allocReg();
        $out = '  ' . $res . " = alloca i64\n";
        if ($arms === []) {
            $bg = $this->ssa->allocReg();
            $out .= '  ' . $bg . ' = getelementptr inbounds i8, ptr ' . $objPtr
                  . ', i64 ' . (string)$defOff . "\n";
            $bagI = $this->ssa->allocReg();
            $out .= '  ' . $bagI . ' = load i64, ptr ' . $bg . "\n";
            $bagP = $this->ssa->allocReg();
            $out .= '  ' . $bagP . ' = inttoptr i64 ' . $bagI . " to ptr\n";
            $this->lastValue = $bagP;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $out .= $this->emitLoadClassId($objPtr);
        $cid = $this->classIdReg;
        $end = $this->ssa->allocLabel('bag.end');
        $def = $this->ssa->allocLabel('bag.default');
        $caseMap = [];
        $bodies = '';
        foreach ($arms as $cd) {
            $lbl = $this->ssa->allocLabel('bag.case');
            $caseMap[$cd->classId] = $lbl;
            $bodies .= $lbl . ":\n";
            $g = $this->ssa->allocReg();
            $bodies .= '  ' . $g . ' = getelementptr inbounds i8, ptr ' . $objPtr
                     . ', i64 ' . (string)$cd->bagOffset() . "\n";
            $v = $this->ssa->allocReg();
            $bodies .= '  ' . $v . ' = load i64, ptr ' . $g . "\n";
            $bodies .= '  store i64 ' . $v . ', ptr ' . $res . "\n";
            $bodies .= '  br label %' . $end . "\n";
        }
        $switch = $this->emitAdaptiveClassIdBranch($cid, $caseMap, $def);
        $out .= $switch . $bodies . $def . ":\n";
        $dg = $this->ssa->allocReg();
        $out .= '  ' . $dg . ' = getelementptr inbounds i8, ptr ' . $objPtr
              . ', i64 ' . (string)$defOff . "\n";
        $dv = $this->ssa->allocReg();
        $out .= '  ' . $dv . ' = load i64, ptr ' . $dg . "\n";
        $out .= '  store i64 ' . $dv . ', ptr ' . $res . "\n";
        $out .= '  br label %' . $end . "\n";
        $out .= $end . ":\n";
        $ld = $this->ssa->allocReg();
        $out .= '  ' . $ld . ' = load i64, ptr ' . $res . "\n";
        $bagP = $this->ssa->allocReg();
        $out .= '  ' . $bagP . ' = inttoptr i64 ' . $ld . " to ptr\n";
        $this->lastValue = $bagP;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /** A coercive string -> int|float cast of a typed sink: a non-numeric string is the sink's TypeError, not 0. */
    private function emitNumericStrGuard(Cast $c, string $sp): string
    {
        if ($c->typeErr === '') { return ''; }
        $this->rt->needsTaggedEq = true;
        $num = $this->ssa->allocReg();
        $bad = $this->ssa->allocReg();
        $out = '  ' . $num . ' = call i1 @__mir_is_numeric_str(ptr ' . $sp . ")\n";
        $out .= '  ' . $bad . ' = xor i1 ' . $num . ", true\n";
        $keep = $this->lastValue;
        $keepT = $this->lastValueType;
        $out .= $this->emitThrowIf($bad, 'TypeError', $c->typeErr);
        $this->lastValue = $keep;
        $this->lastValueType = $keepT;
        return $out;
    }

    private function emitCast(Cast $n): string
    {
        $c = $n;
        $ok = $c->operand->type->kind;
        $out = $c->target === 'float' ? $this->emitNodeFloatSink($c->operand) : $this->emitNode($c->operand);
        // Every arm of a runtime-dispatched `(array)` takes its own count (the array arm
        // retains, `[$v]` co-owns $v), so an OWNED temp operand is dead after it:
        // `(array) Resolver::resolve($name)` leaked the resolved array per Laravel request.
        $castOperandOwned = $c->target === 'array'
            && $this->own->classifyTemp($c->operand, $this->lastCallWasBuiltin) > 0;
        // `(array) new Bag()` / `(array) make()`: the object is a temp with no
        // other owner; the array result co-owns everything it copied out.
        $castObjFlavor = $c->target === 'array' && $ok === Type::KIND_OBJ
            ? $this->freshRcArgFlavor($c->operand) : '';
        if ($castObjFlavor !== '') {
            $out .= $this->coerceToPtr();
            $objp = $this->lastValue;
            $out .= $this->emitCastObjToArray($c);
            $res = $this->lastValue;
            $resTy = $this->lastValueType;
            $oi = $this->ssa->allocReg();
            $out .= '  ' . $oi . ' = ptrtoint ptr ' . $objp . " to i64\n";
            $out .= $this->rcReleaseReg($oi, $castObjFlavor);
            $this->lastValue = $res;
            $this->lastValueType = $resTy;
            return $out;
        }
        if ($c->target === 'string') {
            if ($ok === Type::KIND_STRING) {
                $out .= $this->coerceToPtr();
                // `?string` shares the string kind with null as the null pointer: (string) of it is "".
                if (!$c->keepNull && $c->operand->type->kind === Type::KIND_STRING) {
                    $isNull = $this->ssa->allocReg();
                    $out .= '  ' . $isNull . ' = icmp eq ptr ' . $this->lastValue . ", null\n";
                    $fixed = $this->ssa->allocReg();
                    $out .= '  ' . $fixed . ' = select i1 ' . $isNull . ', ptr ' . $this->strSymBytes('@.cstr.empty')
                          . ', ptr ' . $this->lastValue . "\n";
                    $this->lastValue = $fixed;
                }
                return $out;
            }
            if ($ok === Type::KIND_CELL) {
                $out .= $this->coerceToI64();
                $cv = $this->lastValue;
                $out .= $this->coerceCellToStr($cv);
                if ($c->keepNull) {
                    $isNull = $this->ssa->allocReg();
                    $out .= '  ' . $isNull . ' = icmp eq i64 ' . $cv . ', ' . (string)\Compile\MemoryAbi::CELL_NULL . "\n";
                    $kept = $this->ssa->allocReg();
                    $out .= '  ' . $kept . ' = select i1 ' . $isNull . ', ptr null, ptr ' . $this->lastValue . "\n";
                    $this->lastValue = $kept;
                }
                // A CAST was the one consumer of a fresh cell temp with no
                // owner: the ~30 string builtins get the drop through
                // {@see \Compile\Mir\SsaBuilder::parkCell} and `echo` has its own, but
                // `strlen((string)json_encode($v))` stranded the whole document
                // where `strlen(json_encode($v))` was flat. Sound because the
                // result already CO-OWNS: {@see cellStrResultOwnIr} retains it
                // exactly when it IS the cell's payload.
                if ($this->isFreshCellTemp($c->operand)) {
                    $sv = $this->lastValue;
                    $st = $this->lastValueType;
                    $out .= $this->rcReleaseReg($cv, 'cell');
                    $this->lastValue = $sv;
                    $this->lastValueType = $st;
                }
                return $out;
            }
            $out .= $this->coerceToStr($c->operand);
            return $out;
        }
        if ($c->target === 'int') {
            if ($ok === Type::KIND_STRING) {
                $this->rt->needsStrtol = true;
                $out .= $this->coerceToPtr();
                $sp = $this->lastValue;
                $out .= $this->emitNumericStrGuard($c, $sp);
                $reg = $this->ssa->allocReg();
                $out .= '  ' . $reg . ' = call i64 @__mir_str_to_int(ptr ' . $sp . ')' . "\n";
                // A number cannot reference the text, so a FRESH operand is
                // dead once parsed: `(int)trim(substr($line, 15))` stranded one
                // buffer per header line read. Same rule as the cell arm below.
                $out .= $this->freeStrTemp($c->operand, $sp);
                $this->lastValue = $reg; $this->lastValueType = 'i64';
                return $out;
            }
            if ($ok === Type::KIND_FLOAT) {
                $out .= $this->coerceTo('double');
                $reg = $this->ssa->allocReg();
                $out .= '  ' . $reg . ' = fptosi double ' . $this->lastValue . " to i64\n";
                $this->lastValue = $reg; $this->lastValueType = 'i64';
                return $out;
            }
            if ($ok === Type::KIND_CELL) {
                $this->rt->needsTaggedToInt = true;
                $this->rt->needsStrtol = true;
                $out .= $this->coerceToI64();
                $cv = $this->lastValue;
                $reg = $this->ssa->allocReg();
                $out .= '  ' . $reg . ' = call i64 @__manticore_tagged_to_int(i64 ' . $cv . ")\n";
                // Class A: an int cannot reference the cell, so a fresh temp is
                // dead the instant it has been read.
                if ($this->isFreshCellTemp($c->operand)) { $out .= $this->rcReleaseReg($cv, 'cell'); }
                $this->lastValue = $reg; $this->lastValueType = 'i64';
                return $out;
            }
            $out .= $this->coerceToI64();
            return $out;
        }
        if ($c->target === 'float') {
            if ($ok === Type::KIND_STRING) {
                $this->rt->needsStrtod = true;
                $out .= $this->coerceToPtr();
                $sp = $this->lastValue;
                $out .= $this->emitNumericStrGuard($c, $sp);
                $reg = $this->ssa->allocReg();
                $out .= '  ' . $reg . ' = call double @__mir_php_strtod(ptr ' . $sp . ', ptr null)' . "\n";
                $out .= $this->freeStrTemp($c->operand, $sp);
                $this->lastValue = $reg; $this->lastValueType = 'double';
                return $out;
            }
            if ($ok === Type::KIND_FLOAT) { $out .= $this->coerceTo('double'); return $out; }
            if ($ok === Type::KIND_CELL) {
                $this->rt->needsTaggedToFloat = true;
                $out .= $this->coerceToI64();
                $cv = $this->lastValue;
                $reg = $this->ssa->allocReg();
                $out .= '  ' . $reg . ' = call double @__manticore_tagged_to_double(i64 ' . $cv . ")\n";
                // Class A, as the int arm above.
                if ($this->isFreshCellTemp($c->operand)) { $out .= $this->rcReleaseReg($cv, 'cell'); }
                $this->lastValue = $reg; $this->lastValueType = 'double';
                return $out;
            }
            if ($this->lastValueType === 'double') { return $out; }
            $out .= $this->coerceToI64();
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = sitofp i64 ' . $this->lastValue . " to double\n";
            $this->lastValue = $reg; $this->lastValueType = 'double';
            return $out;
        }
        if ($c->target === 'object') {
            // `(object)$assoc` → a stdClass whose bag is that assoc.
            //
            // The bag is a CELL channel: every reader — a `->prop` read, the
            // generic object walker behind `json_encode`, `get_object_vars` —
            // unboxes what it finds there. A concrete-element array does not
            // hold cells, it holds raw words, so handing its buffer over as the
            // bag published raw ints under a cell contract and every reader
            // decoded them as the double with those bits:
            // `json_encode((object)['k' => 2])` answered `{"k":1.0e-323}`.
            // Cellify at the PRODUCER — the one place that still knows the
            // element's static type — rather than teaching each reader to guess.
            $srcT = $c->operand->type;
            $srcElem = $srcT->element;
            $cellified = false;
            if ($srcT->isArray() && $srcElem !== null
                && $srcElem->kind !== Type::KIND_CELL
                && $srcElem->kind !== Type::KIND_UNKNOWN) {
                $out .= $this->emitCellifyArrayRaw($srcElem, $this->cellifySourceFlavor($c->operand));
                $cellified = true;
            }
            $std = $this->classes['stdClass'] ?? null;
            $bagOff = $std === null ? 16 : $std->bagOffset();
            $size = $std === null ? 24 : $std->instanceSize();
            // A value whose kind is only known at run time takes php's rules
            // per kind, like the `(array)` cast below: an OBJECT is itself
            // (retained — the result is owned on every path), anything else
            // becomes a fresh stdClass over the bag `__mir_cell_to_bag` builds
            // (an array's copy with cell elements, an empty bag for null,
            // `['scalar' => $v]` for a scalar). Reading every cell as the
            // assoc pointer — what this did — inttoptr'd a tagged word:
            // `settype($v, 'object')` over `mixed &$v` SIGSEGV'd in var_dump.
            if ($ok === Type::KIND_OBJ) {
                // An object is itself — retained, so the result is owned like
                // every other path of this cast (an enum ordinal / struct /
                // closure carries no count).
                $out .= $this->coerceToPtr();
                $ot = $c->operand->type;
                if (!$this->objTypeIsStruct($ot) && !$this->isClosureClass($ot->class ?? '')
                    && !$this->isEnumClass($ot->class ?? '')) {
                    $this->rt->needsRc = true;
                    $out .= '  call void @__mir_rc_retain(ptr ' . $this->lastValue . ")\n";
                }
                return $out;
            }
            if ($ok === Type::KIND_CELL || $ok === Type::KIND_UNKNOWN
                || $ok === Type::KIND_UNION || $ok === Type::KIND_STRING
                || $ok === Type::KIND_INT || $ok === Type::KIND_FLOAT
                || $ok === Type::KIND_BOOL || $ok === Type::KIND_NULL) {
                $out .= $this->boxToCell($c->operand->type);
                $out .= $this->coerceToI64();
                $v = $this->lastValue;
                $this->rt->needsTagged = true;
                $this->rt->needsRc = true;
                $slot = $this->ssa->allocReg();
                $out .= '  ' . $slot . " = alloca ptr\n";
                $out .= $this->cellTagIr($v);
                $tag = $this->cellTagReg;
                $objL = $this->ssa->allocLabel('co.obj');
                $bagL = $this->ssa->allocLabel('co.bag');
                $endL = $this->ssa->allocLabel('co.end');
                $isObj = $this->ssa->allocReg();
                $out .= '  ' . $isObj . ' = icmp eq i64 ' . $tag . ", 8\n";
                $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $bagL . "\n";
                $out .= $objL . ":\n";
                $op = $this->ssa->allocReg();
                $out .= '  ' . $op . ' = and i64 ' . $v . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                $opp = $this->ssa->allocReg();
                $out .= '  ' . $opp . ' = inttoptr i64 ' . $op . " to ptr\n";
                $out .= '  call void @__mir_rc_retain(ptr ' . $opp . ")\n";
                $out .= '  store ptr ' . $opp . ', ptr ' . $slot . "\n";
                $out .= '  br label %' . $endL . "\n";
                $out .= $bagL . ":\n";
                $keyP = $this->strLitId($this->pool->intern('scalar'));
                $bagP = $this->ssa->allocReg();
                $out .= '  ' . $bagP . ' = call ptr @__mir_cell_to_bag(i64 ' . $v . ', ptr ' . $keyP . ")\n";
                $bagW = $this->ssa->allocReg();
                $out .= '  ' . $bagW . ' = ptrtoint ptr ' . $bagP . " to i64\n";
                $nobj = $this->ssa->allocReg();
                $out .= '  ' . $nobj . ' = call ptr @__mir_alloc_tagged(i64 ' . (string)$size . ")\n";
                $out .= '  store i64 ' . $this->lib->descSlotValue($std) . ', ptr ' . $nobj . "\n";
                $nrc = $this->ssa->allocReg();
                $out .= '  ' . $nrc . ' = getelementptr inbounds i64, ptr ' . $nobj . ", i64 1\n";
                $out .= '  store i64 1, ptr ' . $nrc . "\n";
                $out .= '  call void @__mir_obj_handle_alloc(ptr ' . $nobj . ")\n";
                $nbg = $this->ssa->allocReg();
                $out .= '  ' . $nbg . ' = getelementptr inbounds i8, ptr ' . $nobj . ', i64 ' . (string)$bagOff . "\n";
                $out .= '  store i64 ' . $bagW . ', ptr ' . $nbg . "\n";
                $out .= '  store ptr ' . $nobj . ', ptr ' . $slot . "\n";
                $out .= '  br label %' . $endL . "\n";
                $out .= $endL . ":\n";
                $res = $this->ssa->allocReg();
                $out .= '  ' . $res . ' = load ptr, ptr ' . $slot . "\n";
                // The node is typed CELL (InferNodes::inferCast): the object of
                // whatever class the dispatch found, boxed.
                $boxed = $this->ssa->allocReg();
                $out .= '  ' . $boxed . ' = call i64 @__manticore_box_object(ptr ' . $res . ")\n";
                $this->markCellBoxed($boxed);
                $this->lastValue = $boxed; $this->lastValueType = 'i64';
                return $out;
            }
            $out .= $this->coerceToPtr();
            $bagI = $this->ssa->allocReg();
            $out .= '  ' . $bagI . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            // The object co-owns the buffer it takes as its bag: a cellified
            // rebuild is a fresh +1, anything else is retained unless it is an
            // owned producer (a literal, a call) — `return (object)$obj` off a
            // local handed the caller a bag the local's release then freed
            // (json_decode through the compiled parser answered `(0) {}`).
            if (!$cellified) {
                $out .= $this->rcRetainByType($c->operand, $bagI, $srcT->isArray() ? $srcT : null, 4);
            }
            $obj = $this->ssa->allocReg();
            $out .= '  ' . $obj . ' = call ptr @__mir_alloc_tagged(i64 ' . (string)$size . ")\n";
            $out .= '  store i64 ' . $this->lib->descSlotValue($std) . ', ptr ' . $obj . "\n";
            $rcg = $this->ssa->allocReg();
            $out .= '  ' . $rcg . ' = getelementptr inbounds i64, ptr ' . $obj . ", i64 1\n";
            $out .= '  store i64 1, ptr ' . $rcg . "\n";
            $out .= '  call void @__mir_obj_handle_alloc(ptr ' . $obj . ")\n";
            $bg = $this->ssa->allocReg();
            $out .= '  ' . $bg . ' = getelementptr inbounds i8, ptr ' . $obj . ', i64 ' . (string)$bagOff . "\n";
            $out .= '  store i64 ' . $bagI . ', ptr ' . $bg . "\n";
            $this->lastValue = $obj; $this->lastValueType = 'ptr';
            return $out;
        }
        if ($c->target === 'array') {
            // A value whose kind is only known at runtime: php's rules are
            // per-kind (array → itself, null → [], object → its properties,
            // scalar → [$v]) so the dispatch has to happen at runtime. Reading
            // EVERY cell as an object and returning its property bag — what this
            // did — walked a string as an object: `(array) $values` on
            // symfony's `string|array $values` faulted on the first line of a
            // run. Also covers a raw scalar, which fell through to the
            // pass-through below and handed back the value AS an array pointer.
            if ($ok === Type::KIND_CELL || $ok === Type::KIND_UNKNOWN
                || $ok === Type::KIND_UNION || $ok === Type::KIND_STRING
                || $ok === Type::KIND_INT || $ok === Type::KIND_FLOAT
                || $ok === Type::KIND_BOOL || $ok === Type::KIND_NULL
                || $this->isEnumType($c->operand->type)) {
                $out .= $this->boxToCell($c->operand->type);
                $out .= $this->coerceToI64();
                $v = $this->lastValue;
                $this->rt->needsTagged = true;
                $slot =$this->ssa->allocReg();
                $out .= '  ' . $slot . " = alloca ptr\n";
                $out .= $this->cellTagIr($v);
                $tag = $this->cellTagReg;
                $arrL = $this->ssa->allocLabel('ca.arr');
                $objChk = $this->ssa->allocLabel('ca.chkobj');
                $objL = $this->ssa->allocLabel('ca.obj');
                $nullChk = $this->ssa->allocLabel('ca.chknull');
                $nullL = $this->ssa->allocLabel('ca.null');
                $scalarL = $this->ssa->allocLabel('ca.scalar');
                $endL = $this->ssa->allocLabel('ca.end');
                $isArr = $this->ssa->allocReg();
                $out .= '  ' . $isArr . ' = icmp eq i64 ' . $tag . ", 7\n";
                $out .= '  br i1 ' . $isArr . ', label %' . $arrL . ', label %' . $objChk . "\n";
                // ARRAY → itself, tag stripped. RETAINED: the null / scalar arms
                // hand back a FRESH array, so the result has to be owned on
                // every path or the consumer cannot have one ownership rule —
                // releasing a borrowed operand buffer is an invalid free, which
                // is what `(array) $values` in getParameterOption tripped.
                $out .= $arrL . ":\n";
                $ap = $this->ssa->allocReg();
                $out .= '  ' . $ap . ' = and i64 ' . $v . ", 281474976710655\n";
                $app = $this->ssa->allocReg();
                $out .= '  ' . $app . ' = inttoptr i64 ' . $ap . " to ptr\n";
                $this->rt->needsRc = true;
                $out .= '  call void @__mir_array_retain(ptr ' . $app . ")\n";
                $out .= '  store ptr ' . $app . ', ptr ' . $slot . "\n";
                $out .= '  br label %' . $endL . "\n";
                // OBJECT → its property bag, as before.
                $out .= $objChk . ":\n";
                $isObj = $this->ssa->allocReg();
                $out .= '  ' . $isObj . ' = icmp eq i64 ' . $tag . ", 8\n";
                $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $nullChk . "\n";
                $out .= $objL . ":\n";
                $op = $this->ssa->allocReg();
                $out .= '  ' . $op . ' = and i64 ' . $v . ", 281474976710655\n";
                $opp = $this->ssa->allocReg();
                $out .= '  ' . $opp . ' = inttoptr i64 ' . $op . " to ptr\n";
                // php's answer is the DECLARED slots plus whatever the dynamic
                // bag holds — the same walk the statically-typed arm below does,
                // dispatched on class_id because the class is only known at
                // runtime. Reading the BAG alone was wrong twice over: a class
                // with declared properties and no bag has no arm, so it fell to
                // the default and loaded its FIRST DECLARED SLOT at stdClass's
                // bag offset as an assoc pointer — `(array)$cellHoldingP`
                // SIGSEGV'd on `public int $id`; and where it did not fault it
                // answered `[]`, which is the `{}` that `json_encode` of an
                // object has been rendering.
                $out .= $this->emitObjectVarsOfPtr($opp, true);
                // OWNED on every arm — no retain here (see the helper).
                $out .= '  store ptr ' . $this->lastValue . ', ptr ' . $slot . "\n";
                $out .= '  br label %' . $endL . "\n";
                // NULL → the empty array.
                $out .= $nullChk . ":\n";
                $isNull = $this->ssa->allocReg();
                $out .= '  ' . $isNull . ' = icmp eq i64 ' . $tag . ", 3\n";
                $out .= '  br i1 ' . $isNull . ', label %' . $nullL . ', label %' . $scalarL . "\n";
                $out .= $nullL . ":\n";
                $e0 = $this->ssa->allocReg();
                $out .= '  ' . $e0 . " = call ptr @__mir_array_alloc(i64 0)\n";
                $out .= '  store i64 0, ptr ' . $e0 . "\n";
                $out .= '  store ptr ' . $e0 . ', ptr ' . $slot . "\n";
                $out .= '  br label %' . $endL . "\n";
                // Any SCALAR → the one-element list `[$v]`, php's rule.
                $out .= $scalarL . ":\n";
                $one = $this->ssa->allocReg();
                $out .= '  ' . $one . " = call ptr @__mir_array_alloc(i64 1)\n";
                $sg = $this->ssa->allocReg();
                $out .= '  ' . $sg . ' = getelementptr inbounds i8, ptr ' . $one . ', i64 '
                      . (string)\Compile\MemoryAbi::ARRAY_HEADER_SIZE . "\n";
                $out .= '  store i64 ' . $v . ', ptr ' . $sg . "\n";
                // The element is OWNED: the operand is a borrow (a parameter,
                // a temporary the caller releases), so co-own its payload.
                $out .= '  call void @__mir_cell_retain(i64 ' . $v . ")\n";
                $out .= '  store i64 1, ptr ' . $one . "\n";
                $ni = $this->ssa->allocReg();
                $out .= '  ' . $ni . ' = getelementptr inbounds i8, ptr ' . $one . ', i64 '
                      . (string)\Compile\MemoryAbi::ARRAY_NEXT_INT_OFFSET . "\n";
                $out .= '  store i64 1, ptr ' . $ni . "\n";
                // The slot holds a boxed cell, so stamp the element repr — and
                // the SHAPE hint alongside it, so a reader decodes the element
                // instead of guessing (the buffer's flags are freshly zeroed,
                // so one store writes both nibbles).
                $fg = $this->ssa->allocReg();
                $out .= '  ' . $fg . ' = getelementptr inbounds i8, ptr ' . $one . ', i64 '
                      . (string)\Compile\MemoryAbi::ARRAY_FLAGS_OFFSET . "\n";
                $out .= '  store i64 ' . (string)(\Compile\MemoryAbi::ARRAY_REPR_CELL
                      | \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) . ', ptr ' . $fg . "\n";
                $out .= '  store ptr ' . $one . ', ptr ' . $slot . "\n";
                $out .= '  br label %' . $endL . "\n";
                $out .= $endL . ":\n";
                if ($castOperandOwned) { $out .= '  call void @__mir_cell_drop(i64 ' . $v . ")\n"; }
                $res = $this->ssa->allocReg();
                $out .= '  ' . $res . ' = load ptr, ptr ' . $slot . "\n";
                $this->lastValue = $res;
                $this->lastValueType = 'ptr';
                return $out;
            }
            // `(array)$obj` → php's answer: the DECLARED slots plus whatever the
            // dynamic bag holds. The declared half is exactly what
            // get_object_vars walks; the bag half needs the CLASS's own offset,
            // because that slot sits AFTER the declared ones — reading it at
            // stdClass's offset on an #[AllowDynamicProperties] class that
            // declares a property loaded that property as an assoc pointer, and
            // `(array)$loose` SIGSEGV'd on `int $declared`.
            //
            // The printers want the bag ALONE (they print the declared slots
            // themselves) and call {@see EmitLlvmBuiltins::biObjBag} for it.
            if ($ok === Type::KIND_OBJ) {
                return $out . $this->emitCastObjToArray($c);
            }
            $out .= $this->coerceToPtr();
            return $out;
        }
        // bool: truthiness → i64 0/1. A cell must unbox by tag (a boxed
        // 0/false/"" has non-zero raw bits → would read truthy).
        if ($ok === Type::KIND_CELL) {
            $this->rt->needsTaggedTruthy = true;
            $out .= $this->coerceToI64();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_tagged_truthy(i64 ' . $this->lastValue . ")\n";
            $this->lastValue = $r; $this->lastValueType = 'i64';
            return $out;
        }
        // Every other kind by the same rule `if` uses: comparing the raw word
        // with 0 answered TRUE for `[]` (a non-null singleton), "0" and ""
        // (non-null buffers) and -0.0 (sign bit set).
        if ($ok === Type::KIND_FLOAT) { return $out . $this->floatTruthy(); }
        $out .= $this->truthinessOf($c->operand->type, $c->operand);
        $out .= $this->coerceToI64();
        $bit = $this->ssa->allocReg();
        $out .= '  ' . $bit . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
        $reg = $this->ssa->allocReg();
        $out .= '  ' . $reg . ' = zext i1 ' . $bit . " to i64\n";
        $this->lastValue = $reg; $this->lastValueType = 'i64';
        return $out;
    }

    /** `(array)$obj` of an object-typed operand already emitted into lastValue. */
    private function emitCastObjToArray(Cast $c): string
    {
        $out = $this->coerceToPtr();
        $objp = $this->lastValue;
        $cls = $c->operand->type->class ?? '';
        $cd = $cls !== '' ? ($this->classes[$cls] ?? null) : null;
        // An interface (no ClassDef), an abstract class or a class with
        // subclasses names no layout: the runtime class decides, as for
        // an erased receiver.
        if ($cd === null || $cd->isAbstract || (!$cd->isFinal && $this->classHasSubclass($cls))) {
            $out .= $this->emitObjectVarsOfPtr($objp, true);
            return $out;
        }
        $declared = $cd->propertyNames !== [];
        $decl = '';
        if ($declared) {
            $out .= $this->emitDeclaredPropsArray($objp, $cls, false, false, true);
            $decl = $this->lastValue;
            if (!$cd->usesBag()) {
                $this->lastValue = $decl; $this->lastValueType = 'ptr';
                return $out;
            }
        } elseif ($cd !== null && !$cd->usesBag()) {
            // Neither declared slots nor a bag: the object ends at its
            // header, so the bag word below would be read past the end.
            $e0 = $this->ssa->allocReg();
            $out .= '  ' . $e0 . " = call ptr @__mir_array_alloc(i64 0)\n";
            $out .= '  store i64 0, ptr ' . $e0 . "\n";
            $this->lastValue = $e0; $this->lastValueType = 'ptr';
            return $out;
        }
        $bagOff = $this->bagOffsetOf($c->operand);
        $bg = $this->ssa->allocReg();
        $out .= '  ' . $bg . ' = getelementptr inbounds i8, ptr ' . $objp . ', i64 ' . (string)$bagOff . "\n";
        $bagI = $this->ssa->allocReg();
        $out .= '  ' . $bagI . ' = load i64, ptr ' . $bg . "\n";
        $bagP = $this->ssa->allocReg();
        $out .= '  ' . $bagP . ' = inttoptr i64 ' . $bagI . " to ptr\n";
        if (!$declared) {
            // CO-OWNED, like every other arm of the cast: the result is
            // owned by whoever consumes it ({@see Ownership::castArrayMints}),
            // and a borrowed bag would be freed out from under the object.
            $this->rt->needsRc = true;
            $out .= '  call void @__mir_array_retain(ptr ' . $bagP . ")\n";
            $this->lastValue = $bagP; $this->lastValueType = 'ptr';
            return $out;
        }
        // Declared first, bag second — php's order, and `+` keeps the
        // left side on a (impossible here) collision. Both halves are
        // cell-repr, so the union's single repr stamp is exact.
        $un = $this->ssa->allocReg();
        $out .= '  ' . $un . ' = call ptr @__mir_array_union(ptr ' . $decl
              . ', ptr ' . $bagP . ")\n";
        // `+` COPIES its left side, co-owning its REPR_CELL elements: the
        // declared map is dead now.
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        $out .= '  call void @__mir_array_release(ptr ' . $decl . ")\n";
        $this->lastValue = $un; $this->lastValueType = 'ptr';
        return $out;
    }

    private function emitIncDec(IncDec $n): string
    {
        $d = $n;
        // A CELL local (typed so by inferIncDec: a `++`'d string, or a `?int` /
        // mixed value): the kind is only known at run time — delegate to the
        // stdlib inc/dec, which returns the next value (int/float/string/null)
        // as a cell. A raw `sub` on the tagged word decremented the TAG
        // (php-cs-fixer's `$tokens[--$previousTokenIndex]` on a ?int index).
        // Post returns the old cell.
        if ($d->type->kind === Type::KIND_CELL || $d->type->kind === Type::KIND_FLOAT) {
            $out = '';
            $ptr = '';
            if (isset($this->locals->globalBacked[$d->name])) {
                $ptr = $this->locals->globalBacked[$d->name];
            } elseif (isset($this->locals->refLocals[$d->name]) && isset($this->locals->slots[$d->name])) {
                $addr = $this->ssa->allocReg();
                $out .= '  ' . $addr . ' = load i64, ptr ' . $this->locals->slots[$d->name] . "\n";
                $ptr = $this->ssa->allocReg();
                $out .= '  ' . $ptr . ' = inttoptr i64 ' . $addr . " to ptr\n";
            } elseif (isset($this->locals->slots[$d->name])) {
                $ptr = $this->locals->slots[$d->name];
            }
            if ($ptr !== '') {
                if ($d->type->kind === Type::KIND_FLOAT) {
                    $old = $this->ssa->allocReg();
                    $new = $this->ssa->allocReg();
                    $op = $d->op === '+' ? 'fadd' : 'fsub';
                    $out .= '  ' . $old . ' = load double, ptr ' . $ptr . "\n";
                    $out .= '  ' . $new . ' = ' . $op . ' double ' . $old . ", 1.0\n";
                    $out .= '  store double ' . $new . ', ptr ' . $ptr . "\n";
                    $this->lastValue = $d->prefix ? $new : $old;
                    $this->lastValueType = 'double';
                    return $out;
                }
                $fn = $d->op === '+' ? '@manticore___mir_str_increment' : '@manticore___mir_str_decrement';
                $old = $this->ssa->allocReg();
                $out .= '  ' . $old . ' = load i64, ptr ' . $ptr . "\n";
                // An inline INT cell (tag 1, 48-bit payload) steps in place;
                // only another kind — or a step out of the 48-bit range — takes
                // the stdlib call. `$tokens[--$index]` over a `?int` index was
                // 5.6% of php-cs-fixer's run spent in the PHP-level body.
                $intHdr = (string)((1 << 48) | \PHP_INT_MIN | 0x7FF0000000000000);
                $hi = $this->ssa->allocReg();
                $out .= '  ' . $hi . ' = and i64 ' . $old . ", -281474976710656\n";
                $isInt = $this->ssa->allocReg();
                $out .= '  ' . $isInt . ' = icmp eq i64 ' . $hi . ', ' . $intHdr . "\n";
                $sh = $this->ssa->allocReg();
                $out .= '  ' . $sh . ' = shl i64 ' . $old . ", 16\n";
                $pv = $this->ssa->allocReg();
                $out .= '  ' . $pv . ' = ashr i64 ' . $sh . ", 16\n";
                $nv = $this->ssa->allocReg();
                $out .= '  ' . $nv . ' = ' . ($d->op === '+' ? 'add' : 'sub') . ' i64 ' . $pv . ", 1\n";
                $sh2 = $this->ssa->allocReg();
                $out .= '  ' . $sh2 . ' = shl i64 ' . $nv . ", 16\n";
                $back = $this->ssa->allocReg();
                $out .= '  ' . $back . ' = ashr i64 ' . $sh2 . ", 16\n";
                $fits = $this->ssa->allocReg();
                $out .= '  ' . $fits . ' = icmp eq i64 ' . $back . ', ' . $nv . "\n";
                $fast = $this->ssa->allocReg();
                $out .= '  ' . $fast . ' = and i1 ' . $isInt . ', ' . $fits . "\n";
                $fastL = $this->ssa->allocLabel('incdec.fast');
                $slowL = $this->ssa->allocLabel('incdec.slow');
                $joinL = $this->ssa->allocLabel('incdec.join');
                $res = $this->ssa->allocReg();
                $out .= '  ' . $res . " = alloca i64\n";
                $out .= '  br i1 ' . $fast . ', label %' . $fastL . ', label %' . $slowL . "\n";
                $out .= $fastL . ":\n";
                $pl = $this->ssa->allocReg();
                $out .= '  ' . $pl . ' = and i64 ' . $nv . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
                $fw = $this->ssa->allocReg();
                $out .= '  ' . $fw . ' = or i64 ' . $pl . ', ' . $intHdr . "\n";
                $out .= '  store i64 ' . $fw . ', ptr ' . $res . "\n";
                $out .= '  br label %' . $joinL . "\n";
                $out .= $slowL . ":\n";
                $sw = $this->ssa->allocReg();
                $out .= '  ' . $sw . ' = call i64 ' . $fn . '(i64 ' . $old . ")\n";
                $out .= '  store i64 ' . $sw . ', ptr ' . $res . "\n";
                $out .= '  br label %' . $joinL . "\n";
                $out .= $joinL . ":\n";
                $new = $this->ssa->allocReg();
                $out .= '  ' . $new . ' = load i64, ptr ' . $res . "\n";
                $out .= '  store i64 ' . $new . ', ptr ' . $ptr . "\n";
                $this->lastValue = $d->prefix ? $new : $old;
                $this->lastValueType = 'i64';
                return $out;
            }
        }
        $instr = $d->op === '+' ? 'add' : 'sub';
        // Static locals (backed by a global cell) and by-ref params / captures
        // (the slot holds a POINTER to the real storage) don't live in a plain
        // i64 slot. `++`/`--` must load/store through the same indirection as
        // Load/StoreLocal, else the write-back hits a stale local and no-ops.
        if (isset($this->locals->globalBacked[$d->name])) {
            $cell = $this->locals->globalBacked[$d->name];
            $old = $this->ssa->allocReg();
            $out = '  ' . $old . ' = load i64, ptr ' . $cell . "\n";
            $out .= $this->emitCheckedInt($instr, $old, '1', false);
            $new = $this->lastValue;
            $out .= '  store i64 ' . $new . ', ptr ' . $cell . "\n";
            $this->lastValue = $d->prefix ? $new : $old;
            $this->lastValueType = 'i64';
            return $out;
        }
        if (isset($this->locals->refLocals[$d->name]) && isset($this->locals->slots[$d->name])) {
            $addr = $this->ssa->allocReg();
            $out = '  ' . $addr . ' = load i64, ptr ' . $this->locals->slots[$d->name] . "\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $addr . " to ptr\n";
            $old = $this->ssa->allocReg();
            $out .= '  ' . $old . ' = load i64, ptr ' . $p . "\n";
            $out .= $this->emitCheckedInt($instr, $old, '1', false);
            $new = $this->lastValue;
            $out .= '  store i64 ' . $new . ', ptr ' . $p . "\n";
            $this->lastValue = $d->prefix ? $new : $old;
            $this->lastValueType = 'i64';
            return $out;
        }
        $slot = $this->locals->slots[$d->name] ?? null;
        if ($slot === null) {
            // No prior assignment seen — treat as starting from 0.
            $slot = $this->ssa->allocReg();
            $this->locals->slots[$d->name] = $slot;
            $out = '  ' . $slot . " = alloca i64\n";
            $out .= '  store i64 0, ptr ' . $slot . "\n";
        } else {
            $out = '';
        }
        $old = $this->ssa->allocReg();
        $out .= '  ' . $old . ' = load i64, ptr ' . $slot . "\n";
        $out .= $this->emitCheckedInt($instr, $old, '1', false);
        $new = $this->lastValue;
        $out .= '  store i64 ' . $new . ', ptr ' . $slot . "\n";
        $this->lastValue = $d->prefix ? $new : $old;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitConcat(Concat $n): string
    {
        $this->rt->needsConcat = true;
        $c = $n;
        // Route confined (Arena) concats through the arena allocator so
        // they are bulk-freed at the frame's mem_arena_leave; escaping
        // ones stay on the heap. The kind comes from InferAllocKind via
        // the MemoryOps contract — EmitLlvm never decides it here. The
        // operand int/float→string coercions are confined too, so they
        // bump-allocate alongside the concat buffer.
        $arena = $n->allocKind === \Compile\Mir\AllocationKind::ARENA;
        if ($arena) { $this->rt->needsArena = true; }
        // Tier-1 fusion: a chain `a.b.c.d` lowers to nested Concat nodes, each
        // doing its own malloc+memcpy (N-1 mallocs, N-2 dead intermediates).
        // Flatten the chain to its leaf operands and build the result in ONE
        // malloc. Operand lengths stay on libc strlen (NOT len@-16) — fusion
        // touches only the allocation count, never the length-read path, so it
        // sidesteps the layout-sensitive self-host heisenbug.
        $ops = [];
        $this->flattenConcat($c, $ops);
        // Adjacent string literals merge into one (ConstFold only folds a fully
        // constant pair bottom-up, so `$x."a"."b"` still arrives as two lits):
        // fewer operands, fewer memcpys, and their length is compile-time known.
        $ops = $this->mergeAdjacentStrConsts($ops);
        if (count($ops) === 1) {
            // Everything merged to one literal (only if ConstFold somehow left
            // it) — just yield that value; immortal, nothing to free.
            $out = $this->emitNode($ops[0]);
            return $out . $this->coerceToStr($ops[0], $arena);
        }
        // The fused path formats int operands straight into the buffer (no
        // int_to_str temp). Use it for >2 operands, and for a 2-operand concat
        // that has an int operand (e.g. `"key".$i`, `$id.":"`); a pure string
        // pair keeps the single-__mir_concat fast path.
        if (count($ops) > 2 || $this->hasIntConcatOperand($ops)) {
            return $this->emitConcatFused($ops, $arena);
        }
        return $this->emitConcatPair($ops[0], $ops[1], $arena);
    }

    /** Two-operand concat via the __mir_concat runtime (the stable path). */
    private function emitConcatPair(Node $l, Node $r, bool $arena): string
    {
        $out = $this->emitNode($l);
        $out .= $this->coerceToStr($l, $arena);
        $lp = $this->lastValue;
        $out .= $this->emitNode($r);
        $out .= $this->coerceToStr($r, $arena);
        $rp = $this->lastValue;
        $reg = $this->ssa->allocReg();
        $fn = $arena ? '@__mir_concat_arena' : '@__mir_concat';
        $out .= '  ' . $reg . ' = call ptr ' . $fn . '(ptr ' . $lp . ', ptr ' . $rp . ")\n";
        // The concat copied both operands' bytes; a freshly-produced operand
        // (int/float/bool coercion temp, a cell / erased coercion — owned
        // uniformly by {@see cellStrResultOwnIr} — or a nested concat /
        // string-builtin call result) is now dead and freed here. Borrowed
        // operands (a literal, a local, a property / element read) are left alone.
        $out .= $this->concatTempRelease($l, $lp);
        $out .= $this->concatTempRelease($r, $rp);
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Collapse runs of adjacent string-literal operands into a single literal.
     * @param Node[] $ops
     * @return Node[]
     */
    private function mergeAdjacentStrConsts(array $ops): array
    {
        /** @var Node[] */
        $merged = [];
        foreach ($ops as $op) {
            $n = count($merged);
            if ($op->kind === Node::KIND_STRING_CONST && $n > 0) {
                $prev = $merged[$n - 1];
                if ($prev->kind === Node::KIND_STRING_CONST) {
                    $cur = $op;
                    $merged[$n - 1] = new StringConst($prev->value . $cur->value, Type::string_());
                    continue;
                }
            }
            $merged[] = $op;
        }
        return $merged;
    }

    /**
     * Fused N-way concat: emit every operand once, sum their lengths, allocate
     * a single buffer, memcpy each in at a running offset, write one NUL. One
     * malloc instead of N-1; no dead intermediate strings to free.
     * @param Node[] $ops
     */
    private function emitConcatFused(array $ops, bool $arena): string
    {
        $empty = $this->strSymBytes('@.cstr.empty');
        $out = '';
        $raws = [];   // coerced operand temp (for the post-copy release); '' for int
        $gptrs = [];  // null→"" guarded ptr (what we memcpy from); '' for int
        $lens = [];   // byte length: a compile-time const for a literal, else strlen
        $intVals = []; // int operand's i64 value reg (formatted in-place), else ''
        foreach ($ops as $op) {
            // An int operand is formatted straight into the buffer via
            // __mir_int_fmt — no int_to_str temp string / memcpy / release.
            if ($op->type->kind === Type::KIND_INT) {
                $out .= $this->emitNode($op);
                $out .= $this->coerceToI64();
                $iv = $this->lastValue;
                $intVals[] = $iv;
                $raws[] = '';
                $gptrs[] = '';
                $l = $this->ssa->allocReg();
                $out .= '  ' . $l . ' = call i64 @__mir_int_len(i64 ' . $iv . ")\n";
                $lens[] = $l;
                continue;
            }
            $intVals[] = '';
            $out .= $this->emitNode($op);
            $out .= $this->coerceToStr($op, $arena);
            $raw = $this->lastValue;
            $raws[] = $raw;
            // A string literal is never null and its length is known at compile
            // time — skip the null-guard AND the runtime strlen scan. Also
            // binary-safe: a literal with an embedded NUL keeps its true byte
            // length here, where libc strlen would truncate it.
            if ($op->kind === Node::KIND_STRING_CONST) {
                $gptrs[] = $raw;
                $lens[] = (string) \strlen($op->value);
                continue;
            }
            // A null `?string` operand concatenates as "" (PHP), not a memcpy
            // of null — map 0 to the empty C-string, exactly like __mir_concat.
            $nn = $this->ssa->allocReg();
            $out .= '  ' . $nn . ' = icmp eq ptr ' . $raw . ", null\n";
            $g = $this->ssa->allocReg();
            $out .= '  ' . $g . ' = select i1 ' . $nn . ', ptr ' . $empty
                  . ', ptr ' . $raw . "\n";
            $gptrs[] = $g;
            // O(1) binary-safe length (len@-16) with a libc-strlen fallback for
            // a raw operand — same contract as __mir_concat.
            $l = $this->ssa->allocReg();
            $out .= '  ' . $l . ' = call i64 @__mir_strlen(ptr ' . $g . ")\n";
            $lens[] = $l;
        }
        $sum = $lens[0];
        $n = count($lens);
        for ($i = 1; $i < $n; $i++) {
            $ns = $this->ssa->allocReg();
            $out .= '  ' . $ns . ' = add i64 ' . $sum . ', ' . $lens[$i] . "\n";
            $sum = $ns;
        }
        $sz = $this->ssa->allocReg();
        $out .= '  ' . $sz . ' = add i64 ' . $sum . ", 1\n";
        $alloc = $arena ? '@__mir_str_alloc_arena' : '@__mir_str_alloc';
        $buf = $this->ssa->allocReg();
        $out .= '  ' . $buf . ' = call ptr ' . $alloc . '(i64 ' . $sz . ")\n";
        // Copy each operand at a running offset: an int operand is formatted
        // in place (__mir_int_fmt), a string operand is memcpy'd.
        $off = '0';
        for ($i = 0; $i < $n; $i++) {
            if ($intVals[$i] !== '') {
                $out .= '  call void @__mir_int_fmt(ptr ' . $buf . ', i64 '
                      . $off . ', i64 ' . $intVals[$i] . ")\n";
            } elseif ($off === '0') {
                $out .= '  call ptr @memcpy(ptr ' . $buf . ', ptr ' . $gptrs[$i]
                      . ', i64 ' . $lens[$i] . ")\n";
            } else {
                $d = $this->ssa->allocReg();
                $out .= '  ' . $d . ' = getelementptr inbounds i8, ptr ' . $buf
                      . ', i64 ' . $off . "\n";
                $out .= '  call ptr @memcpy(ptr ' . $d . ', ptr ' . $gptrs[$i]
                      . ', i64 ' . $lens[$i] . ")\n";
            }
            if ($i < $n - 1) {
                $no = $this->ssa->allocReg();
                $out .= '  ' . $no . ' = add i64 ' . $off . ', ' . $lens[$i] . "\n";
                $off = $no;
            }
        }
        $dend = $this->ssa->allocReg();
        $out .= '  ' . $dend . ' = getelementptr inbounds i8, ptr ' . $buf
              . ', i64 ' . $sum . "\n";
        $out .= '  store i8 0, ptr ' . $dend . "\n";
        foreach ($ops as $i => $op) {
            // Int operands were formatted in place — no temp to release.
            if ($intVals[$i] !== '') { continue; }
            $out .= $this->concatTempRelease($op, $raws[$i]);
        }
        $this->lastValue = $buf;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * Materialize `$this->lastValue` as a string `ptr` for concat:
     * string stays as-is (inttoptr if carried as i64); int / bool /
     * other scalars route through `__mir_int_to_str`. Float text
     * isn't precise yet — it degrades to the integer formatter,
     * which is wrong for fractional values (tracked for a follow-up).
     */
    /**
     * A NaN-boxed cell (already in `$this->lastValue` as i64) → a string ptr,
     * dispatching on its tag.
     *
     * `@__manticore_tagged_to_str` handles every SCALAR tag but has no object
     * arm and cannot grow one: it is a single external body in the central core
     * (`T __manticore_tagged_to_str` in lib/manticore_stdlib.o), linked once for
     * the whole program, so specializing it from one module's class table is the
     * `__mir_rc_release`-with-two-bodies mistake. An object cell therefore fell
     * through to the int arm and rendered the tagged word — `(string)$sxe['id']`
     * printed 38503727592 where php prints the attribute text.
     *
     * The object tag (nibble 8) is branched HERE instead, where the module knows
     * whether it generated `__mir_obj_to_str` ({@see LowerPrelude::objToStrSrc}).
     * A module with no `__toString` class emits the plain call exactly as before.
     */
    /**
     * Make a `(string)$cell` result uniformly OWNED.
     *
     * `__manticore_tagged_to_str` hands back the RAW payload pointer for a
     * string cell (a borrow) and a fresh buffer for everything else, so the
     * ownership of the result was decided at RUNTIME — and the three static
     * predicates therefore had to call it a borrow. Nothing then freed the
     * fresh half: `return (string)$v;` over a mixed value leaked EVERY string
     * it produced, which is `__mc_json_enc`'s scalar arm (json_pretty 62 MB,
     * json_utf8 80 MB, and both grew linearly with the work).
     *
     * The guard is the same pointer compare the runtime's own free walk uses:
     * result == the cell's payload means the borrow arm ran, so take the +1 the
     * caller is about to give back. An immortal literal no-ops on both sides.
     */
    private function cellStrResultOwnIr(string $cellI64, string $resPtr): string
    {
        $this->rt->needsStrRc = true;
        $pay = $this->ssa->allocReg();
        $payp = $this->ssa->allocReg();
        $same = $this->ssa->allocReg();
        $retL = $this->ssa->allocLabel('c2s.own');
        $endL = $this->ssa->allocLabel('c2s.owned');
        $out  = '  ' . $pay . ' = and i64 ' . $cellI64 . ', '
              . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $out .= '  ' . $payp . ' = inttoptr i64 ' . $pay . " to ptr\n";
        $out .= '  ' . $same . ' = icmp eq ptr ' . $resPtr . ', ' . $payp . "\n";
        $out .= '  br i1 ' . $same . ', label %' . $retL . ', label %' . $endL . "\n";
        $out .= $retL . ":\n";
        $out .= '  call void @__mir_rc_retain_str(ptr ' . $resPtr . ")\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        return $out;
    }
    /**
     * `%$res = __mir_obj_to_str($v)` for an object cell. The dispatcher is generated from THIS program's
     * class table, so a library module (the stdlib, whose `str_replace`/`preg_replace` bodies coerce an
     * object subject) has only a local copy with no arm for a user class. A library goes through the hook
     * the main module publishes, falling back to its own copy when no program did.
     */
    private function objToStrCallIr(string $v, string $res): string
    {
        // $this->emitLibrary, not $this->moduleIsLibrary: the latter is false for the stdlib.
        if (!$this->emitLibrary) {
            return '  ' . $res . ' = call ptr @manticore___mir_obj_to_str(i64 ' . $v . ")\n";
        }
        $hk = $this->ssa->allocReg();
        $has = $this->ssa->allocReg();
        $fp = $this->ssa->allocReg();
        $out  = '  ' . $hk . " = load ptr, ptr @__mir_obj_to_str_hook\n";
        $out .= '  ' . $has . ' = icmp ne ptr ' . $hk . ", null\n";
        $out .= '  ' . $fp . ' = select i1 ' . $has . ', ptr ' . $hk . ", ptr @manticore___mir_obj_to_str\n";
        return $out . '  ' . $res . ' = call ptr ' . $fp . '(i64 ' . $v . ")\n";
    }
    private function coerceCellToStr(string $v): string
    {
        $this->rt->needsTaggedToStr = true;
        $this->rt->needsStrRc = true;
        $r = $this->ssa->allocReg();
        $this->lastValue = $r;
        $this->lastValueType = 'ptr';
        return '  ' . $r . ' = call ptr ' . $this->cellToStrHelper() . '(i64 ' . $v . ")\n";
    }

    /**
     * The module's cell → string cast as one function, its result the caller's: a string cell is
     * its payload, retained; an object goes through `__toString` ({@see objToStrCallIr}) when the
     * module has the dispatcher; anything else through `__manticore_tagged_to_str`. Inline, the
     * two diamonds were ~1 KB of IR at each of ~10k sites of a Symfony app.
     */
    private function cellToStrHelper(): string
    {
        $key = $this->hasObjToStr ? 'c2s.obj' : 'c2s';
        $sym = '@' . $this->mirHelperSym($this->hasObjToStr ? '__mc_cell_to_str_o' : '__mc_cell_to_str');
        if (isset($this->dynamicMethodHelpers[$key])) { return $sym; }
        $oldSsa = $this->ssa;
        $oldLast = $this->lastValue;
        $oldLastType = $this->lastValueType;
        $this->ssa = new \Compile\Mir\SsaBuilder();
        $this->ssa->reset();
        $mask = (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK;
        $body = "  %istag = icmp ugt i64 %v, " . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n"
            . "  %ts = lshr i64 %v, 48\n  %nib = and i64 %ts, 15\n"
            . "  %isS = icmp eq i64 %nib, 4\n  %str = and i1 %istag, %isS\n  br i1 %str, label %asstr, label %other\n"
            . "asstr:\n  %pw = and i64 %v, " . $mask . "\n  %p = inttoptr i64 %pw to ptr\n"
            . "  call void @__mir_rc_retain_str(ptr %p)\n  ret ptr %p\nother:\n";
        if ($this->hasObjToStr) {
            $body .= "  %isO = icmp eq i64 %nib, 8\n  %obj = and i1 %istag, %isO\n  br i1 %obj, label %asobj, label %scalar\n"
                . "asobj:\n" . $this->objToStrCallIr('%v', '%os') . "  ret ptr %os\nscalar:\n";
        }
        $body .= "  %r = call ptr @__manticore_tagged_to_str(i64 %v)\n" . $this->cellStrResultOwnIr('%v', '%r') . "  ret ptr %r\n";
        $this->dynamicMethodHelpers[$key] = 'define internal ptr ' . $sym . "(i64 %v) {\nentry:\n" . $body . "}\n\n";
        $this->ssa = $oldSsa;
        $this->lastValue = $oldLast;
        $this->lastValueType = $oldLastType;
        return $sym;
    }

    /**
     * `(string)` of an object value whose static class resolves no `__toString`
     * (the value is in `lastValue`): through the class-id dispatcher, which calls
     * a subclass's `__toString` or throws php's "Object of class X could not be
     * converted to string" Error — the address was printed as a decimal. A
     * closure throws outright. Null when `$operand` is not such an object.
     */
    private function objectWithoutToStringIr(Node $operand): ?string
    {
        $k = $operand->type->kind;
        if ($k === Type::KIND_CLOSURE) {
            $thr = new \Compile\Mir\Call('__mir_throw_error',
                [new \Compile\Mir\StringConst('Object of class Closure could not be converted to string', Type::string_())],
                Type::cell());
            $out = $this->emitBuiltin($thr) ?? '';
            $this->lastValue = $this->strSymBytes('@.cstr.empty');
            $this->lastValueType = 'ptr';
            return $out;
        }
        if ($k !== Type::KIND_OBJ) { return null; }
        $out = $this->boxToCell($operand->type);
        $out .= $this->coerceToI64();
        $out .= $this->coerceCellToStr($this->lastValue);
        return $out;
    }

    private function coerceToStr(Node $operand, bool $arena = false): string
    {
        if ($operand->type->kind === Type::KIND_STRING) {
            return $this->coerceToPtr();
        }
        // null in a string context → "" (PHP), not "0" from the int path.
        if ($operand->type->kind === Type::KIND_NULL) {
            $this->lastValue = $this->strSymBytes('@.cstr.empty');
            $this->lastValueType = 'ptr';
            return '';
        }
        // bool → "1" / "" (the int path rendered false as "0").
        if ($operand->type->kind === Type::KIND_BOOL) {
            $out = $this->coerceToI64();
            $nz = $this->ssa->allocReg();
            $out .= '  ' . $nz . ' = icmp ne i64 ' . $this->lastValue . ", 0\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = select i1 ' . $nz . ', ptr ' . $this->litStr('1')
                  . ', ptr ' . $this->strSymBytes('@.cstr.empty') . "\n";
            $this->lastValue = $r;
            $this->lastValueType = 'ptr';
            return $out;
        }
        // A tagged cell (mixed) → dispatch on its tag at runtime. A FRESH
        // cell temp keeps its tagged word parked by the result ptr, so the
        // concat's release ({@see EmitLlvm::concatTempRelease}) can drop the
        // cell as well as the text it owns.
        if ($operand->type->kind === Type::KIND_CELL) {
            $out = $this->coerceToI64();
            $cv = $this->lastValue;
            $out .= $this->coerceCellToStr($cv);
            if ($this->isFreshCellTemp($operand)) { $this->ssa->parkCell($this->lastValue, $cv); }
            return $out;
        }
        // An ERASED operand may carry either a boxed cell or a raw i64, and
        // falling through to the int path printed the tagged word itself:
        // symfony's `' <comment>'.$namespace['id'].'</comment>'` rendered
        // "-3377656686641632" where the namespace name belonged, because
        // `$namespace` is an element of an erased array and the subscript is a
        // cell. Decide at runtime — a NaN-boxed word goes through the tag
        // dispatch, a raw one that the allocator stamped as an array renders
        // "Array" like php, and anything else keeps the integer rendering.
        //
        // An ARRAY-typed operand takes the same path rather than the int
        // formatter below. Nothing about an array is integer-ish, so reaching
        // that formatter only ever means the static type was wrong about the
        // carrier — the same symfony line, where one string-keyed store had
        // retyped the whole erased local to vec[array] ({@see
        // \Compile\Mir\Passes\InferNodes::inferStoreElement}). A static claim
        // must not be enough to format a word as a decimal.
        if ($operand->type->kind === Type::KIND_UNKNOWN || $operand->type->isArray()) {
            $this->rt->needsTaggedToStr = true;
            $this->rt->needsIntStr = true;
            if ($arena) { $this->rt->needsArena = true; }
            $out = $this->coerceToI64();
            $v = $this->lastValue;
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . " = alloca ptr\n";
            $isBox = $this->ssa->allocReg();
            $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $v . ", -4503599627370496\n";
            $boxL = $this->ssa->allocLabel('cs.box');
            $rawL = $this->ssa->allocLabel('cs.raw');
            $probeL = $this->ssa->allocLabel('cs.probe');
            $intL = $this->ssa->allocLabel('cs.int');
            $endL = $this->ssa->allocLabel('cs.end');
            $out .= '  br i1 ' . $isBox . ', label %' . $boxL . ', label %' . $rawL . "\n";
            $out .= $boxL . ":\n";
            // Same tag dispatch as the CELL branch above — a boxed word reaching
            // an erased operand may just as well be an object cell.
            $out .= $this->coerceCellToStr($v);
            $out .= '  store ptr ' . $this->lastValue . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $endL . "\n";
            // Raw: only a container stamps an allocator magic at ptr-8, so an
            // array is the one non-scalar a raw word can be identified as. The
            // bounds are the house predicate — a small int would dereference
            // 0xFFFF…F9 and a raw double is above every userspace address.
            $out .= $rawL . ":\n";
            $out .= $this->plausiblePtrIr($v);
            $out .= '  br i1 ' . $this->plausiblePtrReg . ', label %' . $probeL
                  . ', label %' . $intL . "\n";
            $out .= $probeL . ":\n";
            $rp = $this->ssa->allocReg();
            $out .= '  ' . $rp . ' = inttoptr i64 ' . $v . " to ptr\n";
            $tp = $this->ssa->allocReg();
            $out .= '  ' . $tp . ' = getelementptr inbounds i8, ptr ' . $rp . ", i64 -8\n";
            $tw = $this->ssa->allocReg();
            $out .= '  ' . $tw . ' = load i64, ptr ' . $tp . "\n";
            $isArr = null;
            foreach ([\Compile\MemoryAbi::ARRAY_TAG_MAGIC, \Compile\MemoryAbi::ARRAY_TAG_ARENA,
                      \Compile\MemoryAbi::ASSOC_TAG_MAGIC] as $magic) {
                $eq = $this->ssa->allocReg();
                $out .= '  ' . $eq . ' = icmp eq i64 ' . $tw . ', ' . (string)$magic . "\n";
                if ($isArr === null) { $isArr = $eq; continue; }
                $or = $this->ssa->allocReg();
                $out .= '  ' . $or . ' = or i1 ' . $isArr . ', ' . $eq . "\n";
                $isArr = $or;
            }
            $asel = $this->ssa->allocReg();
            $out .= '  ' . $asel . ' = select i1 ' . $isArr . ', ptr '
                  . $this->strSymBytes('@.ts.array') . ', ptr null' . "\n";
            $out .= '  store ptr ' . $asel . ', ptr ' . $slot . "\n";
            $out .= '  br i1 ' . $isArr . ', label %' . $endL . ', label %' . $intL . "\n";
            $out .= $intL . ":\n";
            $ifn = $arena ? '@__mir_int_to_str_arena' : '@__mir_int_to_str';
            $rs = $this->ssa->allocReg();
            $out .= '  ' . $rs . ' = call ptr ' . $ifn . '(i64 ' . $v . ")\n";
            $out .= '  store ptr ' . $rs . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $endL . "\n";
            $out .= $endL . ":\n";
            $res = $this->ssa->allocReg();
            $out .= '  ' . $res . ' = load ptr, ptr ' . $slot . "\n";
            $this->lastValue = $res;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $ts = $this->toStringClassOf($operand);
        if ($ts !== '') {
            return $this->emitToStringCall($ts, $this->staticClassOf($operand));
        }
        if ($operand->type->kind === Type::KIND_UNION) {
            $u = $this->emitUnionToString($operand->type);
            if ($u !== '') { return $u; }
        }
        $noStr = $this->objectWithoutToStringIr($operand);
        if ($noStr !== null) {
            return $noStr;
        }
        // When the result feeds an arena-bound consumer (an Arena concat),
        // the coercion buffer is confined too — bump-allocate it so it is
        // freed at the same scope exit instead of leaking on the heap.
        if ($operand->type->kind === Type::KIND_FLOAT) {
            $this->rt->needsFloatStr = true;
            $out = $this->coerceTo('double');
            $reg = $this->ssa->allocReg();
            $fn = $arena ? '@__mir_float_to_str_arena' : '@__mir_float_to_str';
            if ($arena) { $this->rt->needsArena = true; }
            $out .= '  ' . $reg . ' = call ptr ' . $fn . '(double ' . $this->lastValue . ")\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'ptr';
            return $out;
        }
        $this->rt->needsIntStr = true;
        $out = $this->coerceToI64();
        $reg = $this->ssa->allocReg();
        $fn = $arena ? '@__mir_int_to_str_arena' : '@__mir_int_to_str';
        if ($arena) { $this->rt->needsArena = true; }
        $out .= '  ' . $reg . ' = call ptr ' . $fn . '(i64 ' . $this->lastValue . ")\n";
        $this->lastValue = $reg;
        $this->lastValueType = 'ptr';
        return $out;
    }

    /**
     * `$a <=> $b` → i64 -1/0/+1, each operand evaluated ONCE. Mirrors emitCmp's
     * routing: two typed arrays go to the recursive array compare, raw numbers
     * keep an inline icmp/fcmp, and everything else boxes and walks PHP's table
     * through tagged_compare (so a numeric string, a bool or a null operand
     * juggles). Two arrays whose element representation the runtime can't
     * normalize keep the old pointer answer rather than guess.
     */
    /** A raw number / bool operand of `<=>` as its php truth value, i64 0/1
     *  (a NAN is true, as `(bool)NAN` is); lastValue ← it. */
    private function spaceshipBoolWord(string $v, string $vt, string $kind): string
    {
        $b = $this->ssa->allocReg();
        if ($vt === 'double' || $kind === Type::KIND_FLOAT) {
            $out = '  ' . $b . ' = fcmp une double ' . $v . ", 0.0\n";
        } elseif ($vt === 'i1') {
            $this->lastValue = $v;
            $z = $this->ssa->allocReg();
            $this->lastValue = $z;
            $this->lastValueType = 'i64';
            return '  ' . $z . ' = zext i1 ' . $v . " to i64\n";
        } else {
            $out = '  ' . $b . ' = icmp ne i64 ' . $v . ", 0\n";
        }
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $b . " to i64\n";
        $this->lastValue = $z;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitSpaceship(\Compile\Mir\Spaceship $n): string
    {
        $out = $this->emitNode($n->left);
        $l = $this->lastValue; $lt = $this->lastValueType;
        $out .= $this->emitNode($n->right);
        $r = $this->lastValue; $rt = $this->lastValueType;
        $lk = $n->left->type->kind;
        $rk = $n->right->type->kind;
        $bothArr = $lk === Type::KIND_ARRAY && $rk === Type::KIND_ARRAY;

        if ($bothArr) {
            $eka = $this->elemChainOf($n->left->type->element);
            $ekb = $this->elemChainOf($n->right->type->element);
            if ($eka !== self::EK_NONE && $ekb !== self::EK_NONE
                && !$this->idElemMismatch($n->left->type->element, $n->right->type->element)
                && $this->chainsComparable($eka, $ekb)) {
                $this->rt->needsTaggedCompare = true;
                $lp = $l;
                if ($lt !== 'ptr') { $lp = $this->ssa->allocReg(); $out .= '  ' . $lp . ' = inttoptr i64 ' . $l . " to ptr\n"; }
                $rp = $r;
                if ($rt !== 'ptr') { $rp = $this->ssa->allocReg(); $out .= '  ' . $rp . ' = inttoptr i64 ' . $r . " to ptr\n"; }
                $res = $this->ssa->allocReg();
                $out .= '  ' . $res . ' = call i64 @__mir_array_compare(ptr ' . $lp . ', i64 ' . $eka
                      . ', ptr ' . $rp . ', i64 ' . $ekb . ")\n";
                $this->lastValue = $res;
                $this->lastValueType = 'i64';
                return $out;
            }
        }
        $sPair = $this->structPair($n->left->type, $n->right->type);
        if ($sPair !== '') {
            return $out . $this->structCmpIr($sPair, $l, $lt, $r, $rt, false);
        }
        // Objects and enum cases: php's object compare ({@see looseObjCmpIr}).
        if ($this->looseObjPair($n->left->type, $n->right->type, true)) {
            return $out . $this->looseObjCmpIr($l, $lt, $n->left->type, $r, $rt, $n->right->type, false);
        }
        // Raw numbers: an inline compare, no boxing. int/bool ride i64; anything
        // with a float side goes through doubles.
        $lRawNum = $lk === Type::KIND_INT || $lk === Type::KIND_BOOL || $lk === Type::KIND_FLOAT;
        $rRawNum = $rk === Type::KIND_INT || $rk === Type::KIND_BOOL || $rk === Type::KIND_FLOAT;
        if ($lRawNum && $rRawNum) {
            // A bool beside a number compares as two BOOLS (`true <=> 5` is 0,
            // `false <=> 0.0` is 0): php converts the number, not the bool.
            if (($lk === Type::KIND_BOOL) !== ($rk === Type::KIND_BOOL)) {
                $out .= $this->spaceshipBoolWord($l, $lt, $lk);
                $l = $this->lastValue; $lt = 'i64';
                $out .= $this->spaceshipBoolWord($r, $rt, $rk);
                $r = $this->lastValue; $rt = 'i64';
                $lk = Type::KIND_BOOL;
                $rk = Type::KIND_BOOL;
            }
            $useF = $lk === Type::KIND_FLOAT || $rk === Type::KIND_FLOAT
                || $lt === 'double' || $rt === 'double';
            if ($useF) {
                $ld = $l;
                if ($lt !== 'double') { $ld = $this->ssa->allocReg(); $out .= '  ' . $ld . ' = sitofp i64 ' . $l . " to double\n"; }
                $rd = $r;
                if ($rt !== 'double') { $rd = $this->ssa->allocReg(); $out .= '  ' . $rd . ' = sitofp i64 ' . $r . " to double\n"; }
                $lt2 = $this->ssa->allocReg();
                $out .= '  ' . $lt2 . ' = fcmp olt double ' . $ld . ', ' . $rd . "\n";
                // php's ZEND_THREEWAY_COMPARE: `a == b ? 0 : (a < b ? -1 : 1)`,
                // so a NAN on either side is UNCOMPARABLE, 1 — not the 0 an
                // `ogt` test gave (which made `NAN <=> 1.0` "equal").
                $gt = $this->ssa->allocReg();
                $out .= '  ' . $gt . ' = fcmp oeq double ' . $ld . ', ' . $rd . "\n";
                $sel = $this->ssa->allocReg();
                $out .= '  ' . $sel . ' = select i1 ' . $gt . ', i64 0, i64 1' . "\n";
                $res = $this->ssa->allocReg();
                $out .= '  ' . $res . ' = select i1 ' . $lt2 . ', i64 -1, i64 ' . $sel . "\n";
                $this->lastValue = $res;
                $this->lastValueType = 'i64';
                return $out;
            }
            $lt2 = $this->ssa->allocReg();
            $out .= '  ' . $lt2 . ' = icmp slt i64 ' . $l . ', ' . $r . "\n";
            $gt = $this->ssa->allocReg();
            $out .= '  ' . $gt . ' = icmp sgt i64 ' . $l . ', ' . $r . "\n";
            $sel = $this->ssa->allocReg();
            $out .= '  ' . $sel . ' = select i1 ' . $gt . ', i64 1, i64 0' . "\n";
            $res = $this->ssa->allocReg();
            $out .= '  ' . $res . ' = select i1 ' . $lt2 . ', i64 -1, i64 ' . $sel . "\n";
            $this->lastValue = $res;
            $this->lastValueType = 'i64';
            return $out;
        }
        // Two arrays the chain can't describe (a raw obj element): boxing would
        // tell the tagged runtime the elements are cells. Keep the old answer.
        if (!$bothArr) {
            $this->rt->needsTaggedCompare = true;
            $this->lastValue = $l; $this->lastValueType = $lt;
            $out .= $this->shallowBoxToCell($n->left->type);
            $li = $this->lastValue;
            $this->lastValue = $r; $this->lastValueType = $rt;
            $out .= $this->shallowBoxToCell($n->right->type);
            $ri = $this->lastValue;
            $res = $this->ssa->allocReg();
            $out .= '  ' . $res . ' = call i64 @__manticore_tagged_compare(i64 ' . $li
                  . ', i64 ' . $ri . ")\n";
            $this->lastValue = $res;
            $this->lastValueType = 'i64';
            return $out;
        }
        $li = $l;
        if ($lt === 'ptr') { $li = $this->ssa->allocReg(); $out .= '  ' . $li . ' = ptrtoint ptr ' . $l . " to i64\n"; }
        $ri = $r;
        if ($rt === 'ptr') { $ri = $this->ssa->allocReg(); $out .= '  ' . $ri . ' = ptrtoint ptr ' . $r . " to i64\n"; }
        $ltr = $this->ssa->allocReg();
        $out .= '  ' . $ltr . ' = icmp ult i64 ' . $li . ', ' . $ri . "\n";
        $gtr = $this->ssa->allocReg();
        $out .= '  ' . $gtr . ' = icmp ugt i64 ' . $li . ', ' . $ri . "\n";
        $sel = $this->ssa->allocReg();
        $out .= '  ' . $sel . ' = select i1 ' . $gtr . ', i64 1, i64 0' . "\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = select i1 ' . $ltr . ', i64 -1, i64 ' . $sel . "\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function emitNumericCmpTail(Cmp $c, string $out, string $l, string $r, string $lt, string $rt, string $lk, string $rk, bool $isEq, bool $isNe): string
    {
        // Float comparison when either side carries a double.
        // Use the operand-aware coercion path: strings require strtod and
        // tagged cells require tagged_to_double; only raw integer/bool
        // carriers use sitofp. The old generic sitofp path treated a ptr
        // returned by __mir_int_to_str as i64, producing invalid split IR.
        if ($lt === 'double' || $rt === 'double'
            || $lk === Type::KIND_FLOAT || $rk === Type::KIND_FLOAT) {
            $this->lastValue = $l;
            $this->lastValueType = $lt;
            $out .= $this->coerceDoubleOperand($c->left);
            $ld = $this->lastValue;
            $this->lastValue = $r;
            $this->lastValueType = $rt;
            $out .= $this->coerceDoubleOperand($c->right);
            $rd = $this->lastValue;

            $cmpReg = $this->ssa->allocReg();
            $out .= '  ' . $cmpReg . ' = fcmp ' . $this->cmpPredicateF($c->op)
                  . ' double ' . $ld . ', ' . $rd . "\n";
            $extReg = $this->ssa->allocReg();
            $out .= '  ' . $extReg . ' = zext i1 ' . $cmpReg . " to i64\n";
            $this->lastValue = $extReg;
            $this->lastValueType = 'i64';
            return $out;
        }

        // A tagged-cell operand (e.g. `strpos(...)` → int|false) carries
        // its int payload NaN-boxed; the raw carrier is meaningless in a
        // numeric compare. Unbox to the signed int (false → 0) so
        // `strpos(...) > 0` / `< 0` / `=== 3` work. Restrict to numeric
        // contexts — an ordering op, or eq/ne against an int/bool side —
        // so a `string|false` cell (`getenv`) isn't mangled. (`=== false`
        // returned above via the tag-compare branch.)
        $numericCtx = (!$isEq && !$isNe)
            || $rk === Type::KIND_INT || $rk === Type::KIND_BOOL
            || $lk === Type::KIND_INT || $lk === Type::KIND_BOOL;
        if ($lk === Type::KIND_CELL && $numericCtx) {
            if ($lt === 'ptr') { $tmp = $this->ssa->allocReg(); $out .= '  ' . $tmp . ' = ptrtoint ptr ' . $l . " to i64\n"; $l = $tmp; $lt = 'i64'; }
            $this->rt->needsTagged = true;
            $u = $this->ssa->allocReg();
            $out .= '  ' . $u . ' = call i64 @__manticore_unbox_int(i64 ' . $l . ")\n";
            $l = $u; $lt = 'i64';
        }
        if ($rk === Type::KIND_CELL && $numericCtx) {
            if ($rt === 'ptr') { $tmp = $this->ssa->allocReg(); $out .= '  ' . $tmp . ' = ptrtoint ptr ' . $r . " to i64\n"; $r = $tmp; $rt = 'i64'; }
            $this->rt->needsTagged = true;
            $u = $this->ssa->allocReg();
            $out .= '  ' . $u . ' = call i64 @__manticore_unbox_int(i64 ' . $r . ")\n";
            $r = $u; $rt = 'i64';
        }
        // Handle comparison (identity / equality of vec / assoc / obj
        // handles, e.g. `$x !== []`): the carrier is i64, so a ptr operand
        // (a fresh array-literal / alloc) must be ptrtoint'd first.
        if ($lt === 'ptr') {
            $lp = $this->ssa->allocReg();
            $out .= '  ' . $lp . ' = ptrtoint ptr ' . $l . " to i64\n";
            $l = $lp;
        }
        if ($rt === 'ptr') {
            $rp = $this->ssa->allocReg();
            $out .= '  ' . $rp . ' = ptrtoint ptr ' . $r . " to i64\n";
            $r = $rp;
        }
        $pred = $this->cmpPredicate($c->op);
        $cmpReg = $this->ssa->allocReg();
        $out .= '  ' . $cmpReg . ' = icmp ' . $pred . ' i64 ' . $l . ', ' . $r . "\n";
        $extReg = $this->ssa->allocReg();
        $out .= '  ' . $extReg . ' = zext i1 ' . $cmpReg . " to i64\n";
        $this->lastValue = $extReg;
        $this->lastValueType = 'i64';
        return $out;
    }


    /**
     * An object-ish static type: a raw object pointer that php compares as an
     * object — `obj<C>` (not an enum, whose carrier is an ordinal) or an
     * object UNION. The one predicate every compare site routes by.
     */
    private function isObjishType(Type $t): bool
    {
        if ($t->kind === Type::KIND_UNION) {
            // An enum atom is an ORDINAL carrier; such a union has no pointer
            // to compare (InferTypes::objUnion no longer forms one).
            foreach ($t->atoms as $a) {
                if (isset($this->enums[$a->class ?? ''])) { return false; }
            }
            return true;
        }
        return $t->kind === Type::KIND_OBJ && !isset($this->enums[$t->class ?? '']);
    }

    /**
     * `$obj === $cell` identity: i1 in lastValue. `$oi` is the raw object word,
     * `$ci` a cell word that may be boxed or (erased) raw. The same instance iff
     * the cell holds an object whose payload is that pointer — a boxed
     * non-object never is.
     */
    private function objCellSameIr(string $oi, string $ci): string
    {
        $out = '';
        $isBox = $this->ssa->allocReg();
        $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $ci . ", -4503599627370496\n";
        $pm = $this->ssa->allocReg();
        $out .= '  ' . $pm . ' = and i64 ' . $ci . ", 281474976710655\n";
        $pay = $this->ssa->allocReg();
        $out .= '  ' . $pay . ' = select i1 ' . $isBox . ', i64 ' . $pm . ', i64 ' . $ci . "\n";
        $out .= $this->cellTagIr($ci);
        $tag = $this->cellTagReg;
        $isObjTag = $this->ssa->allocReg();
        $out .= '  ' . $isObjTag . ' = icmp eq i64 ' . $tag . ", 8\n";
        $okKind = $this->ssa->allocReg();
        $out .= '  ' . $okKind . ' = select i1 ' . $isBox . ', i1 ' . $isObjTag . ", i1 true\n";
        $same = $this->ssa->allocReg();
        $out .= '  ' . $same . ' = icmp eq i64 ' . $pay . ', ' . $oi . "\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = and i1 ' . $okKind . ', ' . $same . "\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i1';
        return $out;
    }

    /**
     * php's LOOSE compare of two operands at least one of which is object-ish
     * and the other object-ish or a cell ({@see isObjishType}): both are boxed
     * (a cell passes through) and the tagged runtime decides — identity, then
     * {@see objCompareRuntime}'s structural compare. `$eq` true → `==` (i64
     * 1/0), false → `<=>` (i64 -1/0/1). The one normalisation `==`, `<=>`,
     * ordering and `switch` share.
     */
    private function looseObjCmpIr(string $l, string $lt, Type $lT, string $r, string $rt, Type $rT, bool $eq): string
    {
        $this->rt->needsTaggedEq = true;
        $this->rt->needsTaggedCompare = true;
        $this->lastValue = $l; $this->lastValueType = $lt;
        $out = $this->shallowBoxToCell($lT);
        $li = $this->lastValue;
        $this->lastValue = $r; $this->lastValueType = $rt;
        $out .= $this->shallowBoxToCell($rT);
        $ri = $this->lastValue;
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = call i64 @' . ($eq ? '__manticore_tagged_loose_eq' : '__manticore_tagged_compare')
              . '(i64 ' . $li . ', i64 ' . $ri . ")\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** The `#[Struct]` class a static type names, or '' — a headerless value. */
    private function structClassOf(Type $t): string
    {
        if ($t->kind !== Type::KIND_OBJ) { return ''; }
        $cn = $t->class ?? '';
        return ($cn !== '' && isset($this->classes[$cn]) && $this->classes[$cn]->isStruct) ? $cn : '';
    }

    /**
     * The module's compare helper for `#[Struct]` class `$cls`:
     * `i64 (ptr a, ptr b)` answering `==` (1/0) when `$eq`, else `<=>`
     * (-1/0/1). A struct has NO header — no descriptor for the runtime compare
     * to read ({@see objCompareRuntime} sees only STRUCT_TAG_MAGIC) — but its
     * layout is fixed and known here, so php's property-wise compare is
     * unrolled over it: each field in declaration order, loaded at its width
     * and boxed ({@see EmitLlvmObjects::emitFixedPropLoad}), the first
     * difference deciding; a nested struct field recurses into its own
     * helper. Emitted once per module per (class, mode).
     */
    private function structCmpSym(string $cls, bool $eq): string
    {
        $key = $cls . '|' . ($eq ? 'e' : 'c');
        if (isset($this->scmpSyms[$key])) { return $this->scmpSyms[$key]; }
        $sym = '@' . $this->mirHelperSym('__mir_scmp_' . ($eq ? 'e_' : 'c_') . $this->mangle($cls));
        $this->scmpSyms[$key] = $sym;
        $savedV = $this->lastValue;
        $savedT = $this->lastValueType;
        $this->rt->needsTaggedEq = true;
        $this->rt->needsTaggedCompare = true;
        $cd = $this->classes[$cls];
        $same = $eq ? '1' : '0';
        $body = "entry:\n  %same = icmp eq ptr %a, %b\n  br i1 %same, label %yes, label %nn\n";
        $body .= "nn:\n  %an = icmp eq ptr %a, null\n  %bn = icmp eq ptr %b, null\n  %anyn = or i1 %an, %bn\n";
        $body .= "  br i1 %anyn, label %nul, label %f0\n";
        // One side null (both null is the same pointer): php's null against an
        // object — unequal, and null orders first.
        $body .= "nul:\n" . ($eq ? "  ret i64 0\n" : "  %nr = select i1 %an, i64 -1, i64 1\n  ret i64 %nr\n");
        $i = 0;
        foreach ($cd->propertyNames as $pn) {
            $pt = $cd->propertyTypes[$pn] ?? null;
            if ($pt === null) { continue; }
            $body .= 'f' . (string)$i . ":\n";
            $sub = $this->structClassOf($pt);
            if ($sub !== '') {
                $off = (string)$cd->propertyOffset($pn);
                $ga = $this->ssa->allocReg(); $gb = $this->ssa->allocReg();
                $body .= '  ' . $ga . ' = getelementptr inbounds i8, ptr %a, i64 ' . $off . "\n";
                $body .= '  ' . $gb . ' = getelementptr inbounds i8, ptr %b, i64 ' . $off . "\n";
                $va = $this->ssa->allocReg(); $vb = $this->ssa->allocReg();
                $body .= '  ' . $va . ' = load ptr, ptr ' . $ga . "\n";
                $body .= '  ' . $vb . ' = load ptr, ptr ' . $gb . "\n";
                $r = $this->ssa->allocReg();
                $body .= '  ' . $r . ' = call i64 ' . $this->structCmpSym($sub, $eq) . '(ptr ' . $va . ', ptr ' . $vb . ")\n";
            } else {
                $body .= $this->emitFixedPropLoad('%a', $cd, $pn);
                $ca = $this->lastValue;
                $body .= $this->emitFixedPropLoad('%b', $cd, $pn);
                $cb = $this->lastValue;
                $r = $this->ssa->allocReg();
                $body .= '  ' . $r . ' = call i64 @' . ($eq ? '__manticore_tagged_loose_eq' : '__manticore_tagged_compare')
                       . '(i64 ' . $ca . ', i64 ' . $cb . ")\n";
            }
            $stop = $this->ssa->allocReg();
            $body .= '  ' . $stop . ' = icmp ' . ($eq ? 'eq' : 'ne') . ' i64 ' . $r . ", 0\n";
            $out = $this->ssa->allocLabel('scmp.out');
            $body .= '  br i1 ' . $stop . ', label %' . $out . ', label %f' . (string)($i + 1) . "\n";
            $body .= $out . ":\n  ret i64 " . ($eq ? '0' : $r) . "\n";
            $i = $i + 1;
        }
        $body .= 'f' . (string)$i . ":\n  br label %yes\n";
        $body .= "yes:\n  ret i64 " . $same . "\n";
        $this->scmpExtraBodies .= 'define internal i64 ' . $sym . "(ptr %a, ptr %b) {\n" . $body . "}\n\n";
        $this->lastValue = $savedV;
        $this->lastValueType = $savedT;
        return $sym;
    }

    /**
     * Two operands of ONE `#[Struct]` class under a loose compare: the struct's
     * compare helper. lastValue ← i64 (`==`: 1/0; else `<=>`: -1/0/1).
     */
    private function structCmpIr(string $cls, string $l, string $lt, string $r, string $rt, bool $eq): string
    {
        $out = '';
        $lp = $l;
        if ($lt !== 'ptr') { $lp = $this->ssa->allocReg(); $out .= '  ' . $lp . ' = inttoptr i64 ' . $l . " to ptr\n"; }
        $rp = $r;
        if ($rt !== 'ptr') { $rp = $this->ssa->allocReg(); $out .= '  ' . $rp . ' = inttoptr i64 ' . $r . " to ptr\n"; }
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = call i64 ' . $this->structCmpSym($cls, $eq) . '(ptr ' . $lp . ', ptr ' . $rp . ")\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** The one struct class both static types name, or ''. */
    private function structPair(Type $a, Type $b): string
    {
        $sa = $this->structClassOf($a);
        return ($sa !== '' && $sa === $this->structClassOf($b)) ? $sa : '';
    }

    /** Whether a loose compare of these two static types takes {@see looseObjCmpIr}. */
    private function looseObjPair(Type $a, Type $b, bool $ordering = false): bool
    {
        $ae = $this->isEnumType($a);
        $be = $this->isEnumType($b);
        // `E::A == E::B` of ONE enum is its ordinals — the cheap path stays.
        // Ordering is not: php's enums are uncomparable.
        if ($ae && $be && !$ordering && $a->class === $b->class) { return false; }
        $ao = $this->isObjishType($a) || $ae;
        $bo = $this->isObjishType($b) || $be;
        if (!$ao && !$bo) { return false; }
        return ($ao || $a->kind === Type::KIND_CELL) && ($bo || $b->kind === Type::KIND_CELL);
    }

    /**
     * An ordering op over a `tagged_compare`-shaped result: php evaluates
     * `a > b` as `b < a` and `a >= b` as `b <= a`, so the caller hands the
     * operands SWAPPED for those two ({@see orderSwaps}) and this reads the
     * result with `<` / `<=`. That is what keeps an UNCOMPARABLE pair (<=>
     * answers 1 both ways: objects of different classes, enum cases, arrays
     * missing a key) false under every ordering. Result: i1 zext'd to i64.
     */
    private function orderedFromCmpIr(string $cmp, string $op): string
    {
        $pred = ($op === '<' || $op === '>') ? 'slt' : 'sle';
        $pr = $this->ssa->allocReg();
        $out = '  ' . $pr . ' = icmp ' . $pred . ' i64 ' . $cmp . ", 0\n";
        $res = $this->ssa->allocReg();
        $out .= '  ' . $res . ' = zext i1 ' . $pr . " to i64\n";
        $this->lastValue = $res;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function orderSwaps(string $op): bool
    {
        return $op === '>' || $op === '>=';
    }

    private function emitCmp(Cmp $n): string
    {
        $c = $n;
        if (self::numCmpNode($c)) {
            return $this->numCmp($c);
        }
        // null beside a float compares as BOOLS (php: null <=> x converts both),
        // so a NAN operand is truthy, not an unordered double.
        if (\in_array($c->op, ['<', '<=', '>', '>='], true)
            && (($c->left->type->kind === Type::KIND_NULL && $c->right->type->kind === Type::KIND_FLOAT)
                || ($c->left->type->kind === Type::KIND_FLOAT && $c->right->type->kind === Type::KIND_NULL))) {
            return $this->emitCmp(new Cmp(
                new \Compile\Mir\Cast('bool', $c->left, Type::bool_()),
                new \Compile\Mir\Cast('bool', $c->right, Type::bool_()), $c->op));
        }
        // A loose compare of an object against a string compares its
        // __toString() with the string; the object's address was compared.
        if ($c->op !== '===' && $c->op !== '!==') {
            $lo = $c->left->type;
            $ro = $c->right->type;
            if ($lo->kind === Type::KIND_OBJ && $ro->kind === Type::KIND_STRING
                && $this->resolveMethodClass($lo->class ?? '', '__toString') !== '') {
                return $this->emitCmp(new Cmp(new \Compile\Mir\Cast('string', $c->left, Type::string_()), $c->right, $c->op));
            }
            if ($ro->kind === Type::KIND_OBJ && $lo->kind === Type::KIND_STRING
                && $this->resolveMethodClass($ro->class ?? '', '__toString') !== '') {
                return $this->emitCmp(new Cmp($c->left, new \Compile\Mir\Cast('string', $c->right, Type::string_()), $c->op));
            }
        }
        // `X === null` / `!== null` (and == / !=) — null-ness is a
        // compile-time property of the operand's type (the i64 carrier
        // can't tell null from int 0 at runtime). Evaluate the non-null
        // side for its side effects, then yield the constant.
        $leftNull = $c->left->kind === Node::KIND_NULL_CONST;
        $rightNull = $c->right->kind === Node::KIND_NULL_CONST;
        $op = $c->op;
        $isEq = ($op === '===' || $op === '==');
        $isNe = ($op === '!==' || $op === '!=');
        // LOOSE `X == null` does NOT test null-ness — PHP juggles it. Against a
        // STRING, NULL becomes "" and they compare as strings, so `null == ""`
        // is true but `null == "0"` is FALSE (the bool row would call "0" falsy
        // and wrongly answer true). Against anything else both sides go to bool,
        // so `null == false`, `null == 0` and `null == []` are all true. Folding
        // this to a constant off the static type (as the strict path below does,
        // soundly) answered false for every one of them.
        $looseNullKinds = [
            Type::KIND_STRING => true, Type::KIND_NULL  => true, Type::KIND_OBJ   => true,
            Type::KIND_UNION  => true,
            Type::KIND_CLOSURE => true, Type::KIND_CELL => true, Type::KIND_UNKNOWN => true,
            Type::KIND_ARRAY  => true, Type::KIND_FLOAT => true, Type::KIND_INT   => true,
            Type::KIND_BOOL   => true,
        ];
        if (($leftNull || $rightNull) && ($isEq || $isNe)
            && !($op === '===' || $op === '!==') && !($leftNull && $rightNull)
            && isset($looseNullKinds[($leftNull ? $c->right : $c->left)->type->kind])) {
            $other = $leftNull ? $c->right : $c->left;
            $ok = $other->type->kind;
            $chunks = [$this->emitNode($other)];
            $res = null;
            if ($ok === Type::KIND_STRING) {
                $chunks[] = $this->coerceToPtr();
                $len = $this->ssa->allocReg();
                $chunks[] = '  ' . $len . ' = call i64 @__mir_strlen(ptr ' . $this->lastValue . ")\n";
                $b = $this->ssa->allocReg();
                $chunks[] = '  ' . $b . ' = icmp ' . ($isEq ? 'eq' : 'ne') . ' i64 ' . $len . ", 0\n";
                $res = $this->ssa->allocReg();
                $chunks[] = '  ' . $res . ' = zext i1 ' . $b . " to i64\n";
            } elseif ($ok === Type::KIND_NULL) {
                $res = $isEq ? '1' : '0';
            } elseif ($this->isObjishType($other->type)) {
                // An object is always truthy, so it is never loosely null — but
                // a `?C` / nullable-union carrier may BE null (a 0 pointer).
                $chunks[] = $this->coerceToI64();
                $b = $this->ssa->allocReg();
                $chunks[] = '  ' . $b . ' = icmp ' . ($isEq ? 'eq' : 'ne') . ' i64 ' . $this->lastValue . ", 0\n";
                $res = $this->ssa->allocReg();
                $chunks[] = '  ' . $res . ' = zext i1 ' . $b . " to i64\n";
            } elseif ($ok === Type::KIND_OBJ || $ok === Type::KIND_CLOSURE) {
                // An enum case / a closure is always truthy, so never loosely null.
                $res = $isEq ? '0' : '1';
            } elseif ($ok === Type::KIND_CELL || $ok === Type::KIND_UNKNOWN) {
                $this->rt->needsTaggedEq = true;
                $chunks[] = $this->coerceToI64();
                $cv = $this->lastValue;
                $nb = $this->ssa->allocReg();
                $chunks[] = '  ' . $nb . " = call i64 @__manticore_box_null()\n";
                $e = $this->ssa->allocReg();
                $chunks[] = '  ' . $e . ' = call i64 @__manticore_tagged_loose_eq(i64 ' . $nb . ', i64 ' . $cv . ")\n";
                $res = $e;
                if ($isNe) {
                    $res = $this->ssa->allocReg();
                    $chunks[] = '  ' . $res . ' = xor i64 ' . $e . ", 1\n";
                }
            } elseif ($ok === Type::KIND_ARRAY) {
                $this->rt->needsTagged = true;
                $this->rt->needsTaggedTruthy = true;
                $chunks[] = $this->coerceToPtr();
                $ba = $this->ssa->allocReg();
                $chunks[] = '  ' . $ba . ' = call i64 @__manticore_box_array(ptr ' . $this->lastValue . ")\n";
                $tv = $this->ssa->allocReg();
                $chunks[] = '  ' . $tv . ' = call i64 @__manticore_tagged_truthy(i64 ' . $ba . ")\n";
                $b = $this->ssa->allocReg();
                $chunks[] = '  ' . $b . ' = icmp ' . ($isEq ? 'eq' : 'ne') . ' i64 ' . $tv . ", 0\n";
                $res = $this->ssa->allocReg();
                $chunks[] = '  ' . $res . ' = zext i1 ' . $b . " to i64\n";
            } elseif ($ok === Type::KIND_FLOAT) {
                $chunks[] = $this->coerceTo('double');
                $b = $this->ssa->allocReg();
                $chunks[] = '  ' . $b . ' = fcmp ' . ($isEq ? 'oeq' : 'une')
                      . ' double ' . $this->lastValue . ", 0.000000e+00\n";
                $res = $this->ssa->allocReg();
                $chunks[] = '  ' . $res . ' = zext i1 ' . $b . " to i64\n";
            } elseif ($ok === Type::KIND_INT || $ok === Type::KIND_BOOL) {
                $chunks[] = $this->coerceToI64();
                $b = $this->ssa->allocReg();
                $chunks[] = '  ' . $b . ' = icmp ' . ($isEq ? 'eq' : 'ne') . ' i64 ' . $this->lastValue . ", 0\n";
                $res = $this->ssa->allocReg();
                $chunks[] = '  ' . $res . ' = zext i1 ' . $b . " to i64\n";
            }
            if ($res !== null) {
                $this->lastValue = $res;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
        }
        if (($leftNull || $rightNull) && ($isEq || $isNe)) {
            $other = $leftNull ? $c->right : $c->left;
            // Pointer-carried operands (string / obj / vec / assoc / closure)
            // and unknown-typed ones (e.g. a `null`-initialised accumulator
            // that unions to `unknown`) are genuinely null at runtime when
            // their i64 carrier is 0. Compare the carrier instead of folding
            // to a compile-time constant from the static type — the fold is
            // only valid for scalars (int/float/bool can't carry null) and a
            // literally-null operand.
            $ok = $other->type->kind;
            // A `mixed`/cell operand carries its type in a NaN tag — a boxed
            // null (tag NULL=3) is NOT i64 0, so compare the tag at runtime.
            // (`$o === null` in an SPL offsetSet is the canonical case.)
            //
            // …UNLESS the operand is a cell PROPERTY whose slot is not
            // self-describing. A `mixed` property with even one store the
            // NaN-boxing cannot take — a `\Closure`, which is a header-less
            // struct and never rc-managed — keeps the WHOLE slot raw
            // ({@see cellPropBoxed}), so its `null` default is a bare 0 and the
            // tag decode reads that as a double: kind 6, never 3, and
            // `$this->fn !== null` answered TRUE on a freshly-constructed
            // object. Such a slot carries either shape, so it takes the same
            // dual test as an erased operand below.
            if (!($leftNull && $rightNull) && $ok === Type::KIND_CELL) {
                $chunks = [$this->emitNode($other)];
                $chunks[] = $this->coerceToI64();
                $chunks[] = $this->cellTagIr($this->lastValue);
                $tag = $this->cellTagReg;
                $r = $this->ssa->allocReg();
                $chunks[] = '  ' . $r . ' = icmp ' . ($isEq ? 'eq' : 'ne')
                      . ' i64 ' . $tag . ", 3\n";
                $z = $this->ssa->allocReg();
                $chunks[] = '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
                $this->lastValue = $z;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
            // An ERASED operand carries EITHER shape, so both have to be tested:
            // a raw 0 pointer and a NaN-boxed NULL (tag 3). Testing only the
            // carrier said "not null" for every boxed null — `array_shift` on an
            // empty array answers one, and symfony's
            // `while (null !== $token = array_shift($this->parsed))` therefore
            // ran forever past the end of its token list.
            if (!($leftNull && $rightNull)
                && $ok === Type::KIND_UNKNOWN) {
                $chunks = [$this->emitNode($other)];
                $chunks[] = $this->coerceToI64();
                $cv = $this->lastValue;
                $zc = $this->ssa->allocReg();
                $chunks[] = '  ' . $zc . ' = icmp eq i64 ' . $cv . ", 0\n";
                $chunks[] = $this->cellTagIr($cv);
                $nc = $this->ssa->allocReg();
                $chunks[] = '  ' . $nc . ' = icmp eq i64 ' . $this->cellTagReg . ", 3\n";
                $any = $this->ssa->allocReg();
                $chunks[] = '  ' . $any . ' = or i1 ' . $zc . ', ' . $nc . "\n";
                $r = $any;
                if ($isNe) {
                    $r = $this->ssa->allocReg();
                    $chunks[] = '  ' . $r . ' = xor i1 ' . $any . ", true\n";
                }
                $z = $this->ssa->allocReg();
                $chunks[] = '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
                $this->lastValue = $z;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
            $ptrCarried = $ok === Type::KIND_STRING || $ok === Type::KIND_OBJ
                || $ok === Type::KIND_ARRAY || $ok === Type::KIND_UNION
                || $ok === Type::KIND_CLOSURE;
            if (!($leftNull && $rightNull) && $ptrCarried) {
                $chunks = [$this->emitNode($other)];
                $chunks[] = $this->coerceToI64();
                $r = $this->ssa->allocReg();
                $chunks[] = '  ' . $r . ' = icmp ' . ($isEq ? 'eq' : 'ne')
                      . ' i64 ' . $this->lastValue . ", 0\n";
                $z = $this->ssa->allocReg();
                $chunks[] = '  ' . $z . ' = zext i1 ' . $r . " to i64\n";
                $this->lastValue = $z;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
            /** @var string[] $chunks */
        $chunks = [];
            if (!$leftNull)  { $chunks[] = $this->emitNode($c->left); }
            if (!$rightNull) { $chunks[] = $this->emitNode($c->right); }
            $otherIsNull = ($leftNull && $rightNull) || $other->type->kind === Type::KIND_NULL;
            $res = $isEq ? ($otherIsNull ? '1' : '0') : ($otherIsNull ? '0' : '1');
            $this->lastValue = $res;
            $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }
        // `===` / `!==` between two statically-different scalar kinds folds to
        // false / true: PHP's strict compare demands identical types, and
        // int/float/bool all ride the same raw i64|double carrier. Without the
        // fold the generic path compares carriers, so `0 === false`, `1 === true`
        // and `0 === 0.0` all came out true. Both sides are still emitted — the
        // operands may have side effects. (string/null carry distinctly and are
        // handled above; cell/unknown stay runtime-tagged and must not fold.)
        $lkS = $c->left->type->kind;
        $rkS = $c->right->type->kind;
        $rawScalar = [Type::KIND_INT => true, Type::KIND_FLOAT => true, Type::KIND_BOOL => true];
        if (($op === '===' || $op === '!==')
            && isset($rawScalar[$lkS]) && isset($rawScalar[$rkS])
            && $lkS !== $rkS) {
            $chunks = [$this->emitNode($c->left)];
            $chunks[] = $this->emitNode($c->right);
            $this->lastValue = ($op === '===') ? '0' : '1';
            $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }

        // `cell === false` / `!== false` (e.g. `strpos(...) === false`).
        // A NaN-boxed value is false iff its tag is BOOL(2) AND its payload bit
        // is 0 — box_bool packs the value into bit 0. Testing the tag ALONE was
        // right for the `int|false` cells this was written for (their only bool
        // IS false) and wrong for every real `mixed`: a boxed TRUE has tag 2 as
        // well, so `$r !== false` read false for a handler that returned true.
        $lCell = $c->left->type->kind === Type::KIND_CELL;
        $rCell = $c->right->type->kind === Type::KIND_CELL;
        $lFalse = $c->left->kind === Node::KIND_BOOL_CONST && !$c->left->value;
        $rFalse = $c->right->kind === Node::KIND_BOOL_CONST && !$c->right->value;
        if (($isEq || $isNe) && (($lCell && $rFalse) || ($rCell && $lFalse))) {
            $cellNode = $lCell ? $c->left : $c->right;
            $chunks = [$this->emitNode($cellNode)];
            $chunks[] = $this->coerceToI64();
            $v = $this->lastValue;
            // LOOSE `$m == false` is php's `!$m` — 0, null, "", "0" and an empty
            // array all equal false. Only the strict compare tests the tag.
            if ($op === '==' || $op === '!=') {
                $this->rt->needsTaggedTruthy = true;
                $t = $this->ssa->allocReg();
                $chunks[] = '  ' . $t . ' = call i64 @__manticore_tagged_truthy(i64 ' . $v . ")\n";
                $cmpReg = $this->ssa->allocReg();
                $chunks[] = '  ' . $cmpReg . ' = icmp ' . ($op === '==' ? 'eq' : 'ne') . ' i64 ' . $t . ", 0\n";
                $extReg = $this->ssa->allocReg();
                $chunks[] = '  ' . $extReg . ' = zext i1 ' . $cmpReg . " to i64\n";
                $this->lastValue = $extReg;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
            $chunks[] = $this->cellTagIr($v);
            $tag = $this->cellTagReg;
            $isBool = $this->ssa->allocReg();
            $chunks[] = '  ' . $isBool . ' = icmp eq i64 ' . $tag . ", 2\n";
            $payload = $this->ssa->allocReg();
            $chunks[] = '  ' . $payload . ' = and i64 ' . $v . ", 1\n";
            $isZero = $this->ssa->allocReg();
            $chunks[] = '  ' . $isZero . ' = icmp eq i64 ' . $payload . ", 0\n";
            $isFalse = $this->ssa->allocReg();
            $chunks[] = '  ' . $isFalse . ' = and i1 ' . $isBool . ', ' . $isZero . "\n";
            $cmpReg = $isFalse;
            if ($isNe) {
                $cmpReg = $this->ssa->allocReg();
                $chunks[] = '  ' . $cmpReg . ' = xor i1 ' . $isFalse . ", true\n";
            }
            $extReg = $this->ssa->allocReg();
            $chunks[] = '  ' . $extReg . ' = zext i1 ' . $cmpReg . " to i64\n";
            $this->lastValue = $extReg;
            $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }

        // `$x === []` / `$x !== []` — PHP compares arrays by content, so an
        // empty-array literal operand means "is $x empty?". Comparing the
        // (always-distinct) buffer pointers would make `[] !== []` true.
        // Use the length instead.
        $lEmptyLit = $this->isEmptyArrayLit($c->left);
        $rEmptyLit = $this->isEmptyArrayLit($c->right);
        if (($isEq || $isNe) && ($lEmptyLit || $rEmptyLit)) {
            if ($lEmptyLit && $rEmptyLit) {
                $this->lastValue = $isEq ? '1' : '0';
                $this->lastValueType = 'i64';
                return '';
            }
            $arrNode = $lEmptyLit ? $c->right : $c->left;
            $ak = $arrNode->type->kind;
            if ($ak === Type::KIND_ARRAY || $ak === Type::KIND_UNKNOWN) {
                $chunks = [$this->emitNode($arrNode)];
                $chunks[] = $this->coerceToPtr();
                $ptr = $this->lastValue;
                // The LIVE count: the length word still counts unset entries.
                $chunks[] = $this->arrayCountFromPtrIr($ptr);
                $len = $this->lastValue;
                $cmpReg = $this->ssa->allocReg();
                $chunks[] = '  ' . $cmpReg . ' = icmp ' . ($isEq ? 'eq' : 'ne')
                      . ' i64 ' . $len . ", 0\n";
                if (($op === '===' || $op === '!==') && $ak === Type::KIND_ARRAY) {
                    // a null pointer is a `?array`'s null (the empty array is a buffer): `null === []` is false (#824)
                    $nul = $this->ssa->allocReg();
                    $chunks[] = '  ' . $nul . ' = icmp eq ptr ' . $ptr . ", null\n";
                    $both = $this->ssa->allocReg();
                    $chunks[] = $isEq
                        ? '  ' . $both . ' = select i1 ' . $nul . ', i1 false, i1 ' . $cmpReg . "\n"
                        : '  ' . $both . ' = or i1 ' . $nul . ', ' . $cmpReg . "\n";
                    $cmpReg = $both;
                }
                $extReg = $this->ssa->allocReg();
                $chunks[] = '  ' . $extReg . ' = zext i1 ' . $cmpReg . " to i64\n";
                $this->lastValue = $extReg;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
        }

        $chunks = [$this->emitNode($c->left)];
        $l = $this->lastValue;
        $lt = $this->lastValueType;
        $lk = $c->left->type->kind;
        $chunks[] = $this->emitNode($c->right);
        $r = $this->lastValue;
        $rt = $this->lastValueType;
        $rk = $c->right->type->kind;

        // `cell === enum` / `enum === cell` — an enum case in a cell is
        // box_object(per-case singleton). Box the raw-ordinal enum operand to
        // its singleton cell too and compare carriers: same case → same global
        // → equal (identity); a non-enum cell or a different case differs.
        if ($isEq || $isNe) {
            $lEnum = $lk === Type::KIND_OBJ && isset($this->enums[$c->left->type->class ?? '']);
            $rEnum = $rk === Type::KIND_OBJ && isset($this->enums[$c->right->type->class ?? '']);
            if (($lk === Type::KIND_CELL && $rEnum) || ($lEnum && $rk === Type::KIND_CELL)) {
                if ($lEnum) {
                    $this->lastValue = $l; $this->lastValueType = $lt;
                    $chunks[] = $this->boxToCell($c->left->type);
                    $l = $this->lastValue; $lt = $this->lastValueType;
                } else {
                    $this->lastValue = $r; $this->lastValueType = $rt;
                    $chunks[] = $this->boxToCell($c->right->type);
                    $r = $this->lastValue; $rt = $this->lastValueType;
                }
                if ($lt === 'ptr') { $tmp = $this->ssa->allocReg(); $chunks[] = '  ' . $tmp . ' = ptrtoint ptr ' . $l . " to i64\n"; $l = $tmp; }
                if ($rt === 'ptr') { $tmp = $this->ssa->allocReg(); $chunks[] = '  ' . $tmp . ' = ptrtoint ptr ' . $r . " to i64\n"; $r = $tmp; }
                $cmpReg = $this->ssa->allocReg();
                $chunks[] = '  ' . $cmpReg . ' = icmp ' . ($isEq ? 'eq' : 'ne') . ' i64 ' . $l . ', ' . $r . "\n";
                $z = $this->ssa->allocReg();
                $chunks[] = '  ' . $z . ' = zext i1 ' . $cmpReg . " to i64\n";
                $this->lastValue = $z;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
        }

        // `string === cell` / `cell === string` (strict): equal iff the cell is
        // a string (NaN tag PTR=4) whose bytes match the known string. A
        // non-string cell is never strictly ===. (Loose ==/!= juggles types and
        // is left to the fallthrough.)
        $strictEq = $op === '===' || $op === '!==';
        // UNKNOWN joins CELL here. An erased slot holds EITHER a NaN-boxed cell
        // or a raw string pointer, and the raw fallthrough below inttoptr'd the
        // carrier as-is: symfony's mbstring polyfill reassigns its untyped
        // `$fromEncoding` from a `string|false` call and then compares it to
        // 'BASE64', which dereferenced the tag bits. The carrier is classified
        // at RUNTIME instead, so neither shape is guessed at.
        $lCellish = $lk === Type::KIND_CELL || $lk === Type::KIND_UNKNOWN;
        $rCellish = $rk === Type::KIND_CELL || $rk === Type::KIND_UNKNOWN;
        // A `callable` against a cell: the callable's word may be raw, the cell's
        // never is, so the same array compared unequal to itself.
        if ($strictEq && $lk === Type::KIND_CLOSURE && $rCellish) {
            $this->lastValue = $l; $this->lastValueType = $lt;
            $chunks[] = $this->boxToCell($c->left->type);
            $l = $this->lastValue; $lt = $this->lastValueType; $lk = Type::KIND_CELL; $lCellish = true;
        } elseif ($strictEq && $rk === Type::KIND_CLOSURE && $lCellish) {
            $this->lastValue = $r; $this->lastValueType = $rt;
            $chunks[] = $this->boxToCell($c->right->type);
            $r = $this->lastValue; $rt = $this->lastValueType; $rk = Type::KIND_CELL; $rCellish = true;
        }
        if ($strictEq
            && (($lk === Type::KIND_STRING && $rCellish)
                || ($lCellish && $rk === Type::KIND_STRING))) {
            $this->rt->needsStrcmp = true;
            $leftIsStr = $lk === Type::KIND_STRING;
            $cellI = $leftIsStr ? $r : $l;
            $cellT = $leftIsStr ? $rt : $lt;
            $cellK = $leftIsStr ? $rk : $lk;
            $strV  = $leftIsStr ? $l : $r;
            $strT  = $leftIsStr ? $lt : $rt;
            $ci = $cellI;
            if ($cellT === 'ptr') { $ci = $this->ssa->allocReg(); $chunks[] = '  ' . $ci . ' = ptrtoint ptr ' . $cellI . " to i64\n"; }
            $sp = $strV;
            if ($strT !== 'ptr') { $sp = $this->ssa->allocReg(); $chunks[] = '  ' . $sp . ' = inttoptr i64 ' . $strV . " to ptr\n"; }
            $chunks[] = $this->cellTagIr($ci); $tag = $this->cellTagReg;
            $isStr = $this->ssa->allocReg(); $chunks[] = '  ' . $isStr . ' = icmp eq i64 ' . $tag . ", 4\n";
            $payload = $this->ssa->allocReg(); $payIr = '  ' . $payload . ' = and i64 ' . $ci . ", 281474976710655\n";
            if ($cellK === Type::KIND_UNKNOWN) {
                // Boxed carriers all sit above the NaN header; anything below is
                // the raw pointer itself, comparable when non-null.
                $isBox = $this->ssa->allocReg();
                $chunks[] = '  ' . $isBox . ' = icmp ugt i64 ' . $ci . ", -4503599627370496\n";
                $nn = $this->ssa->allocReg();
                $chunks[] = '  ' . $nn . ' = icmp ne i64 ' . $ci . ", 0\n";
                $ok = $this->ssa->allocReg();
                $chunks[] = '  ' . $ok . ' = select i1 ' . $isBox . ', i1 ' . $isStr . ', i1 ' . $nn . "\n";
                $isStr = $ok;
                $raw = $this->ssa->allocReg();
                $payIr .= '  ' . $raw . ' = select i1 ' . $isBox . ', i64 ' . $payload . ', i64 ' . $ci . "\n";
                $payload = $raw;
            }
            // Guard a null string carrier (a `?string` operand) — skip the deref.
            $stri = $strV;
            if ($strT === 'ptr') { $stri = $this->ssa->allocReg(); $chunks[] = '  ' . $stri . ' = ptrtoint ptr ' . $strV . " to i64\n"; }
            $spNN = $this->ssa->allocReg(); $chunks[] = '  ' . $spNN . ' = icmp ne i64 ' . $stri . ", 0\n";
            $can = $this->ssa->allocReg(); $chunks[] = '  ' . $can . ' = and i1 ' . $isStr . ', ' . $spNN . "\n";
            $cmpL = $this->ssa->allocLabel('streqc.cmp');
            $nsL = $this->ssa->allocLabel('streqc.ns');
            $jnL = $this->ssa->allocLabel('streqc.join');
            $chunks[] = '  br i1 ' . $can . ', label %' . $cmpL . ', label %' . $nsL . "\n";
            $chunks[] = $cmpL . ":\n";
            $chunks[] = $payIr;
            $cp = $this->ssa->allocReg(); $chunks[] = '  ' . $cp . ' = inttoptr i64 ' . $payload . " to ptr\n";
            $eqc = $this->ssa->allocReg(); $chunks[] = '  ' . $eqc . ' = call i1 @__mir_str_eq(ptr ' . $sp . ', ptr ' . $cp . ")\n";
            $chunks[] = '  br label %' . $jnL . "\n";
            $chunks[] = $nsL . ":\n  br label %" . $jnL . "\n";
            $chunks[] = $jnL . ":\n";
            $phi = $this->ssa->allocReg();
            $chunks[] = '  ' . $phi . ' = phi i1 [ ' . $eqc . ', %' . $cmpL . ' ], [ false, %' . $nsL . " ]\n";
            // A fresh string operand dies here, in the join, as on the
            // string-vs-string path: `(string)(int)$key === $key` over an
            // `int|string` key kept one buffer per `array_key_exists()` call.
            $chunks[] = $this->freeStrTemp($leftIsStr ? $c->left : $c->right, $sp);
            $res = $phi;
            if ($op === '!==') { $res = $this->ssa->allocReg(); $chunks[] = '  ' . $res . ' = xor i1 ' . $phi . ", true\n"; }
            $z = $this->ssa->allocReg(); $chunks[] = '  ' . $z . ' = zext i1 ' . $res . " to i64\n";
            $this->lastValue = $z; $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }
        // `obj === cell` / `cell === obj` (strict): PHP identity is "the same
        // instance", so this is a pointer compare — but one side may be NaN-boxed
        // and the other raw, and comparing the carriers verbatim never matched.
        // symfony's Table marks its header/body boundary with
        // `if ($divider === $row)`, where `$row` comes off a generator as a
        // boxed cell and `$divider` is a plain object: the divider was never
        // recognised, `$isHeader` stayed true and the Table drew a header rule
        // above EVERY row. Compare payloads, and only when the cell really holds
        // an object (an erased raw pointer counts — it is what it is).
        // A static object UNION (`$b->decl` off a base class whose subclasses
        // declare `decl` with different classes) is a raw pointer exactly like
        // `obj<…>`: compared verbatim against a boxed cell it never matched, and
        // the self-built compiler's polyfill fold (`$reg === $cdecl`) dropped
        // the class body its own guard declares.
        $lObj = $lk === Type::KIND_OBJ || $lk === Type::KIND_UNION;
        $rObj = $rk === Type::KIND_OBJ || $rk === Type::KIND_UNION;
        if ($strictEq
            && (($lObj && $rCellish) || ($lCellish && $rObj))) {
            $objIsLeft = $lObj;
            $objV = $objIsLeft ? $l : $r;
            $objT = $objIsLeft ? $lt : $rt;
            $ci   = $objIsLeft ? $r : $l;
            $cellT = $objIsLeft ? $rt : $lt;
            $this->lastValue = $ci; $this->lastValueType = $cellT;
            $chunks[] = $this->coerceToI64();
            $ci = $this->lastValue;
            $this->lastValue = $objV; $this->lastValueType = $objT;
            $chunks[] = $this->coerceToI64();
            $chunks[] = $this->objCellSameIr($this->lastValue, $ci);
            $res = $this->lastValue;
            if ($op === '!==') { $nn = $this->ssa->allocReg(); $chunks[] = '  ' . $nn . ' = xor i1 ' . $res . ", true\n"; $res = $nn; }
            $z = $this->ssa->allocReg(); $chunks[] = '  ' . $z . ' = zext i1 ' . $res . " to i64\n";
            $this->lastValue = $z; $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }
        // `cell === float` / `float === cell` (strict): equal iff the cell is a
        // FLOAT (tag 6) whose value equals the float operand. A non-float cell is
        // never strictly === a float. Compare the unboxed double (a float cell is
        // raw double bits under canonical NaN-boxing) — NOT the carrier i64.
        if ($strictEq
            && (($lk === Type::KIND_FLOAT && $rk === Type::KIND_CELL)
                || ($lk === Type::KIND_CELL && $rk === Type::KIND_FLOAT))) {
            $this->rt->needsTaggedToFloat = true;
            $ci    = ($lk === Type::KIND_CELL) ? $l : $r;
            $cellT = ($lk === Type::KIND_CELL) ? $lt : $rt;
            $fltV  = ($lk === Type::KIND_CELL) ? $r : $l;
            $fltT  = ($lk === Type::KIND_CELL) ? $rt : $lt;
            if ($cellT === 'ptr') { $cp = $this->ssa->allocReg(); $chunks[] = '  ' . $cp . ' = ptrtoint ptr ' . $ci . " to i64\n"; $ci = $cp; }
            $fd = $fltV;
            if ($fltT !== 'double') { $fd = $this->ssa->allocReg(); $chunks[] = '  ' . $fd . ' = bitcast i64 ' . $fltV . " to double\n"; }
            $chunks[] = $this->cellTagIr($ci); $tag = $this->cellTagReg;
            $isFlt = $this->ssa->allocReg(); $chunks[] = '  ' . $isFlt . ' = icmp eq i64 ' . $tag . ", 6\n";
            $cd = $this->ssa->allocReg(); $chunks[] = '  ' . $cd . ' = call double @__manticore_tagged_to_double(i64 ' . $ci . ")\n";
            $eqf = $this->ssa->allocReg(); $chunks[] = '  ' . $eqf . ' = fcmp oeq double ' . $cd . ', ' . $fd . "\n";
            $res = $this->ssa->allocReg(); $chunks[] = '  ' . $res . ' = and i1 ' . $isFlt . ', ' . $eqf . "\n";
            if ($op === '!==') { $nn = $this->ssa->allocReg(); $chunks[] = '  ' . $nn . ' = xor i1 ' . $res . ", true\n"; $res = $nn; }
            $z = $this->ssa->allocReg(); $chunks[] = '  ' . $z . ' = zext i1 ' . $res . " to i64\n";
            $this->lastValue = $z; $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }
        // Loose ==/!= between a STRING and a NUMBER (int/float): PHP numeric-string
        // juggling. A numeric string ("10", "1e2") compares BY VALUE; a
        // non-numeric string ("abc") compares with the number cast to string
        // (PHP 8) — which only an infinity's "INF" / "-INF" can match
        // (`__mir_inf_str_eq`). A null `?string` carrier coerces to numeric 0.
        // LOOSE only — `"10" === 10` stays false (distinct types).
        $looseEqNum = $op === '==' || $op === '!=';
        if ($looseEqNum
            && (($lk === Type::KIND_STRING && ($rk === Type::KIND_INT || $rk === Type::KIND_FLOAT))
                || ($rk === Type::KIND_STRING && ($lk === Type::KIND_INT || $lk === Type::KIND_FLOAT)))) {
            $this->rt->needsTaggedEq = true;   // emits __mir_is_numeric_str
            $this->rt->needsStrtod = true;
            $lStr = $lk === Type::KIND_STRING;
            $strV = $lStr ? $l : $r; $strT = $lStr ? $lt : $rt;
            $numV = $lStr ? $r : $l; $numT = $lStr ? $rt : $lt;
            $numK = $lStr ? $rk : $lk;
            $si = $strV;
            if ($strT === 'ptr') { $si = $this->ssa->allocReg(); $chunks[] = '  ' . $si . ' = ptrtoint ptr ' . $strV . " to i64\n"; }
            $sp = $this->ssa->allocReg(); $chunks[] = '  ' . $sp . ' = inttoptr i64 ' . $si . " to ptr\n";
            if ($numK === Type::KIND_FLOAT && $numT === 'double') {
                $nd = $numV;
            } elseif ($numK === Type::KIND_FLOAT) {
                $nd = $this->ssa->allocReg(); $chunks[] = '  ' . $nd . ' = bitcast i64 ' . $numV . " to double\n";
            } else {
                $nd = $this->ssa->allocReg(); $chunks[] = '  ' . $nd . ' = sitofp i64 ' . $numV . " to double\n";
            }
            $snz = $this->ssa->allocReg(); $chunks[] = '  ' . $snz . ' = icmp ne i64 ' . $si . ", 0\n";
            $chkL = $this->ssa->allocLabel('nseq.chk');
            $nullL = $this->ssa->allocLabel('nseq.null');
            $numL = $this->ssa->allocLabel('nseq.num');
            $nnumL = $this->ssa->allocLabel('nseq.nnum');
            $joinL = $this->ssa->allocLabel('nseq.join');
            $chunks[] = '  br i1 ' . $snz . ', label %' . $chkL . ', label %' . $nullL . "\n";
            $chunks[] = $chkL . ":\n";
            $isn = $this->ssa->allocReg(); $chunks[] = '  ' . $isn . ' = call i1 @__mir_is_numeric_str(ptr ' . $sp . ")\n";
            $chunks[] = '  br i1 ' . $isn . ', label %' . $numL . ', label %' . $nnumL . "\n";
            $chunks[] = $numL . ":\n";
            $sd = $this->ssa->allocReg(); $chunks[] = '  ' . $sd . ' = call double @__mir_php_strtod(ptr ' . $sp . ", ptr null)\n";
            $eqn = $this->ssa->allocReg(); $chunks[] = '  ' . $eqn . ' = fcmp oeq double ' . $sd . ', ' . $nd . "\n";
            $chunks[] = '  br label %' . $joinL . "\n";
            $chunks[] = $nnumL . ":\n";
            $ise = $this->ssa->allocReg(); $chunks[] = '  ' . $ise . ' = call i1 @__mir_inf_str_eq(double ' . $nd . ', ptr ' . $sp . ")\n";
            $chunks[] = '  br label %' . $joinL . "\n";
            $chunks[] = $nullL . ":\n";
            $eqz = $this->ssa->allocReg(); $chunks[] = '  ' . $eqz . ' = fcmp oeq double 0.0, ' . $nd . "\n";
            $chunks[] = '  br label %' . $joinL . "\n";
            $chunks[] = $joinL . ":\n";
            $phi = $this->ssa->allocReg();
            $chunks[] = '  ' . $phi . ' = phi i1 [ ' . $eqn . ', %' . $numL . ' ], [ ' . $ise . ', %' . $nnumL . ' ], [ ' . $eqz . ', %' . $nullL . " ]\n";
            $res = $phi;
            if ($isNe) { $res = $this->ssa->allocReg(); $chunks[] = '  ' . $res . ' = xor i1 ' . $phi . ", true\n"; }
            $z = $this->ssa->allocReg(); $chunks[] = '  ' . $z . ' = zext i1 ' . $res . " to i64\n";
            $this->lastValue = $z; $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }
        // String ordering / equality → strcmp(l, r) <pred> 0. Fires when
        // one side is a known string and the other is a string OR unknown
        // (e.g. an `array $args` element whose element type was erased to
        // i64): without this the fallthrough does a POINTER compare, which
        // only accidentally matches interned literals and fails on runtime
        // strings (argv, file reads). A known non-string operand (int /
        // obj / …) is excluded — that stays a value/identity compare.
        $lStrish = $lk === Type::KIND_STRING || $lk === Type::KIND_UNKNOWN;
        $rStrish = $rk === Type::KIND_STRING || $rk === Type::KIND_UNKNOWN;
        if (($lk === Type::KIND_STRING || $rk === Type::KIND_STRING)
            && $lStrish && $rStrish) {
            $this->rt->needsStrcmp = true;
            // i64 carriers for the null guard (a `?string` operand carries 0
            // when null at runtime, e.g. an unset `?string` field).
            $li = $l;
            if ($lt === 'ptr') { $li = $this->ssa->allocReg(); $chunks[] = '  ' . $li . ' = ptrtoint ptr ' . $l . " to i64\n"; }
            $ri = $r;
            if ($rt === 'ptr') { $ri = $this->ssa->allocReg(); $chunks[] = '  ' . $ri . ' = ptrtoint ptr ' . $r . " to i64\n"; }
            $lp = $this->ssa->allocReg();
            $chunks[] = '  ' . $lp . ' = inttoptr i64 ' . $li . " to ptr\n";
            $rp = $this->ssa->allocReg();
            $chunks[] = '  ' . $rp . ' = inttoptr i64 ' . $ri . " to ptr\n";
            // Equality (=== / == / !== / !=): null is a valid operand value
            // (a string is never == to null). strcmp(null, …) dereferences
            // address 0 — guard it: strcmp only when both carriers are
            // non-null; otherwise the result is the i64-carrier identity
            // (both null → equal, one null → unequal).
            $bothKnownStr = $lk === Type::KIND_STRING && $rk === Type::KIND_STRING;
            if (($isEq || $isNe) && ($strictEq || !$bothKnownStr)) {
                $eqr = $this->ssa->allocReg();
                $chunks[] = '  ' . $eqr . ' = call i1 @__mir_str_eq_ns(i64 ' . $li . ', i64 ' . $ri . ")\n";
                $res = $eqr;
                if ($isNe) {
                    $res = $this->ssa->allocReg();
                    $chunks[] = '  ' . $res . ' = xor i1 ' . $eqr . ", true\n";
                }
                $chunks[] = $this->freeStrTemp($c->left, $lp);
                $chunks[] = $this->freeStrTemp($c->right, $rp);
                $extReg = $this->ssa->allocReg();
                $chunks[] = '  ' . $extReg . ' = zext i1 ' . $res . " to i64\n";
                $this->lastValue = $extReg;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
            if ($isEq || $isNe) {
                $lnz = $this->ssa->allocReg();
                $chunks[] = '  ' . $lnz . ' = icmp ne i64 ' . $li . ", 0\n";
                $rnz = $this->ssa->allocReg();
                $chunks[] = '  ' . $rnz . ' = icmp ne i64 ' . $ri . ", 0\n";
                $both = $this->ssa->allocReg();
                $chunks[] = '  ' . $both . ' = and i1 ' . $lnz . ', ' . $rnz . "\n";
                $scLbl = $this->ssa->allocLabel('streq.cmp');
                $idLbl = $this->ssa->allocLabel('streq.id');
                $jnLbl = $this->ssa->allocLabel('streq.join');
                $chunks[] = '  br i1 ' . $both . ', label %' . $scLbl . ', label %' . $idLbl . "\n";
                $chunks[] = $scLbl . ":\n";
                // Two statically-known strings under LOOSE `==` compare
                // NUMERICALLY when both are numeric strings, so `"1.0" == "1"`
                // is true — byte equality alone answered false. An UNKNOWN-typed
                // (erased) operand keeps the plain byte compare: it may not be a
                // string at all, and juggling it here would be a guess.
                $bothKnownStr = $lk === Type::KIND_STRING && $rk === Type::KIND_STRING;
                $eqFn = '@__mir_str_eq';
                if (!$strictEq && $bothKnownStr) {
                    $eqFn = '@__mir_str_loose_eq';
                    $this->rt->needsTaggedEq = true;
                    $this->rt->needsStrtod = true;
                }
                $eqr = $this->ssa->allocReg();
                $chunks[] = '  ' . $eqr . ' = call i1 ' . $eqFn . '(ptr ' . $lp . ', ptr ' . $rp . ")\n";
                $scRes = $eqr;
                if ($isNe) {
                    $scRes = $this->ssa->allocReg();
                    $chunks[] = '  ' . $scRes . ' = xor i1 ' . $eqr . ", true\n";
                }
                $chunks[] = '  br label %' . $jnLbl . "\n";
                $chunks[] = $idLbl . ":\n";
                $idRes = $this->ssa->allocReg();
                $chunks[] = '  ' . $idRes . ' = icmp ' . ($isEq ? 'eq' : 'ne') . ' i64 ' . $li . ', ' . $ri . "\n";
                $chunks[] = '  br label %' . $jnLbl . "\n";
                $chunks[] = $jnLbl . ":\n";
                $phi = $this->ssa->allocReg();
                $chunks[] = '  ' . $phi . ' = phi i1 [ ' . $scRes . ', %' . $scLbl . ' ], [ ' . $idRes . ', %' . $idLbl . " ]\n";
                // A comparison CONSUMES its operands and keeps nothing, so a
                // fresh one dies here — in the join, where both arms have had
                // their read and the pointer registers still dominate. Emitted
                // by the same rule as a concat operand ({@see
                // EmitLlvm::freeStrTemp}); `if (strtolower($x) === 'y')` and
                // `substr($s, 0, 3) === 'abc'` each leaked 64 B PER COMPARISON
                // until this existed, in every scanner and every header path.
                $chunks[] = $this->freeStrTemp($c->left, $lp);
                $chunks[] = $this->freeStrTemp($c->right, $rp);
                $extReg = $this->ssa->allocReg();
                $chunks[] = '  ' . $extReg . ' = zext i1 ' . $phi . " to i64\n";
                $this->lastValue = $extReg;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
            $call = $this->ssa->allocReg();
            // Two statically-known strings order NUMERICALLY when both are
            // numeric ("10" > "9"), else by bytes — as `==` already does.
            $cmpFn = '@__mir_str_cmp';
            if ($lk === Type::KIND_STRING && $rk === Type::KIND_STRING) {
                $cmpFn = '@__mir_str_loose_cmp';
                $this->rt->needsTaggedEq = true;
                $this->rt->needsStrtod = true;
            }
            $chunks[] = '  ' . $call . ' = call i64 ' . $cmpFn . '(ptr ' . $lp . ', ptr ' . $rp . ")\n";
            $cmpReg = $this->ssa->allocReg();
            $chunks[] = '  ' . $cmpReg . ' = icmp ' . $this->cmpPredicate($c->op) . ' i64 ' . $call . ", 0\n";
            // Ordering consumes its operands exactly as equality does.
            $chunks[] = $this->freeStrTemp($c->left, $lp);
            $chunks[] = $this->freeStrTemp($c->right, $rp);
            $extReg = $this->ssa->allocReg();
            $chunks[] = '  ' . $extReg . ' = zext i1 ' . $cmpReg . " to i64\n";
            $this->lastValue = $extReg;
            $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }

        // An object-ish operand (or an enum case) against another or a cell,
        // under `==`/`!=` or an ordering: php compares objects STRUCTURALLY —
        // the whole property table, or a class's own handler — and a raw
        // pointer against a boxed word never even matched the same instance.
        // ONE path, the runtime's ({@see objCompareRuntime}): a static unroll
        // of the declared layout used to stand in for the same-class case, and
        // it disagreed with `<=>`, ignored DateTime's instant and dereferenced an
        // uninitialized typed property.
        $sPair = $strictEq ? '' : $this->structPair($c->left->type, $c->right->type);
        if ($sPair !== '') {
            $swapS = $this->orderSwaps($op);
            $chunks[] = $swapS
                ? $this->structCmpIr($sPair, $r, $rt, $l, $lt, false)
                : $this->structCmpIr($sPair, $l, $lt, $r, $rt, $isEq || $isNe);
            $v = $this->lastValue;
            if ($isEq) { return \implode('', $chunks); }
            if ($isNe) {
                $res = $this->ssa->allocReg();
                $chunks[] = '  ' . $res . ' = xor i64 ' . $v . ", 1\n";
                $this->lastValue = $res;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
            $chunks[] = $this->orderedFromCmpIr($v, $op);
            return \implode('', $chunks);
        }
        // A `Closure` / `callable` slot loosely against another object-ish word:
        // both as cells, so `__mir_obj_compare` sees two closure envs and applies
        // php's fake-closure rule — the raw-carrier compare below was identity
        // only, and a slot holding a callable string / array boxes as what it is.
        $lClo = $lk === Type::KIND_CLOSURE;
        $rClo = $rk === Type::KIND_CLOSURE;
        $cloPeer = [Type::KIND_CLOSURE => true, Type::KIND_OBJ => true, Type::KIND_CELL => true];
        if (($isEq || $isNe) && !$strictEq && ($lClo || $rClo)
            && isset($cloPeer[$lk]) && isset($cloPeer[$rk])) {
            $this->rt->needsTaggedEq = true;
            if ($lk !== Type::KIND_CELL) {
                $this->lastValue = $l; $this->lastValueType = $lt;
                $chunks[] = $this->boxToCell($c->left->type);
                $l = $this->lastValue; $lt = $this->lastValueType;
            }
            if ($rk !== Type::KIND_CELL) {
                $this->lastValue = $r; $this->lastValueType = $rt;
                $chunks[] = $this->boxToCell($c->right->type);
                $r = $this->lastValue; $rt = $this->lastValueType;
            }
            if ($lt === 'ptr') { $tmp = $this->ssa->allocReg(); $chunks[] = '  ' . $tmp . ' = ptrtoint ptr ' . $l . " to i64\n"; $l = $tmp; }
            if ($rt === 'ptr') { $tmp = $this->ssa->allocReg(); $chunks[] = '  ' . $tmp . ' = ptrtoint ptr ' . $r . " to i64\n"; $r = $tmp; }
            $eqr = $this->ssa->allocReg();
            $chunks[] = '  ' . $eqr . ' = call i64 @__manticore_tagged_loose_eq(i64 ' . $l . ', i64 ' . $r . ")\n";
            $res = $eqr;
            if ($isNe) {
                $res = $this->ssa->allocReg();
                $chunks[] = '  ' . $res . ' = xor i64 ' . $eqr . ", 1\n";
            }
            $this->lastValue = $res;
            $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }
        if (!$strictEq && $this->looseObjPair($c->left->type, $c->right->type, !$isEq && !$isNe)) {
            $swap = $this->orderSwaps($op);
            $chunks[] = $swap
                ? $this->looseObjCmpIr($r, $rt, $c->right->type, $l, $lt, $c->left->type, false)
                : $this->looseObjCmpIr($l, $lt, $c->left->type, $r, $rt, $c->right->type, $isEq || $isNe);
            $v = $this->lastValue;
            if ($isEq || $isNe) {
                $res = $v;
                if ($isNe) {
                    $res = $this->ssa->allocReg();
                    $chunks[] = '  ' . $res . ' = xor i64 ' . $v . ", 1\n";
                }
                $this->lastValue = $res;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
            $chunks[] = $this->orderedFromCmpIr($v, $op);
            return \implode('', $chunks);
        }
        // Statically-typed operand pairs the RAW carrier compare gets wrong under
        // PHP's LOOSE `==`, routed through the tagged table instead:
        //   · a BOOL on exactly one side  — the whole compare goes boolean, so
        //     `"a" == true` and `[] == false` are true (raw: carrier bits).
        //   · two STRINGS — two NUMERIC strings compare as numbers, so
        //     `"1.0" == "1"`, `"1e2" == "100"` and `" 1" == "1"` are true
        //     (raw: byte-wise, all false).
        //   · an ARRAY on exactly one side — never equal to a non-array.
        // Elements are never inspected on these rows, so the arrays can be
        // tagged shallowly rather than rebuilt into cell arrays.
        if (($isEq || $isNe) && !$strictEq) {
            $jug = [
                Type::KIND_INT => true, Type::KIND_FLOAT => true, Type::KIND_STRING => true,
                Type::KIND_BOOL => true, Type::KIND_ARRAY => true, Type::KIND_OBJ => true,
            ];
            $boolMix = ($lk === Type::KIND_BOOL) !== ($rk === Type::KIND_BOOL);
            $bothStr = $lk === Type::KIND_STRING && $rk === Type::KIND_STRING;
            $arrMix  = ($lk === Type::KIND_ARRAY) !== ($rk === Type::KIND_ARRAY);
            if (isset($jug[$lk]) && isset($jug[$rk]) && ($boolMix || $bothStr || $arrMix)) {
                $this->rt->needsTaggedEq = true;
                $this->lastValue = $l; $this->lastValueType = $lt;
                $chunks[] = $this->shallowBoxToCell($c->left->type);
                $li = $this->lastValue;
                $this->lastValue = $r; $this->lastValueType = $rt;
                $chunks[] = $this->shallowBoxToCell($c->right->type);
                $ri = $this->lastValue;
                $eqr = $this->ssa->allocReg();
                $chunks[] = '  ' . $eqr . ' = call i64 @__manticore_tagged_loose_eq(i64 '
                      . $li . ', i64 ' . $ri . ")\n";
                $res = $eqr;
                if ($isNe) {
                    $res = $this->ssa->allocReg();
                    $chunks[] = '  ' . $res . ' = xor i64 ' . $eqr . ", 1\n";
                }
                $this->lastValue = $res;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
        }
        // A CELL against a statically-typed BOOL or STRING. PHP's table says a
        // bool on either side makes the whole compare boolean (`"a" == true`),
        // and null-vs-string compares "" against the string (`o(null) == ""`) —
        // neither of which the raw-carrier paths below can express. Box the
        // typed side and let the tagged runtime walk the table. Ints/floats keep
        // the cheaper numeric paths below; strict string===cell already returned
        // through its own tag-guarded branch above.
        if ($isEq || $isNe) {
            $lJug = $lk === Type::KIND_BOOL || $lk === Type::KIND_STRING;
            $rJug = $rk === Type::KIND_BOOL || $rk === Type::KIND_STRING;
            if (($lk === Type::KIND_CELL && $rJug) || ($rk === Type::KIND_CELL && $lJug)) {
                $this->rt->needsTaggedEq = true;
                if ($lk !== Type::KIND_CELL) {
                    $this->lastValue = $l; $this->lastValueType = $lt;
                    $chunks[] = $this->boxToCell($c->left->type);
                    $l = $this->lastValue; $lt = 'i64';
                }
                if ($rk !== Type::KIND_CELL) {
                    $this->lastValue = $r; $this->lastValueType = $rt;
                    $chunks[] = $this->boxToCell($c->right->type);
                    $r = $this->lastValue; $rt = 'i64';
                }
                $li = $l;
                if ($lt === 'ptr') { $li = $this->ssa->allocReg(); $chunks[] = '  ' . $li . ' = ptrtoint ptr ' . $l . " to i64\n"; }
                $ri = $r;
                if ($rt === 'ptr') { $ri = $this->ssa->allocReg(); $chunks[] = '  ' . $ri . ' = ptrtoint ptr ' . $r . " to i64\n"; }
                $fn = $strictEq ? '@__manticore_tagged_strict_eq' : '@__manticore_tagged_loose_eq';
                $eqr = $this->ssa->allocReg();
                $chunks[] = '  ' . $eqr . ' = call i64 ' . $fn . '(i64 ' . $li . ', i64 ' . $ri . ")\n";
                $res = $eqr;
                if ($isNe) {
                    $res = $this->ssa->allocReg();
                    $chunks[] = '  ' . $res . ' = xor i64 ' . $eqr . ", 1\n";
                }
                $this->lastValue = $res;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
        }
        // An ERASED element (vec[unknown]) is not a cell: its nested arrays ride RAW,
        // decoded by the buffer's hint, so the element-chain comparator below would
        // read them as cells. Tag both arrays shallowly and compare by value like a
        // cell does.
        if ($isEq || $isNe) {
            if ($lk === Type::KIND_ARRAY && $rk === Type::KIND_ARRAY
                && (($c->left->type->element !== null && $c->left->type->element->kind === Type::KIND_UNKNOWN)
                    || ($c->right->type->element !== null && $c->right->type->element->kind === Type::KIND_UNKNOWN))) {
                $this->lastValue = $l; $this->lastValueType = $lt;
                $chunks[] = $this->shallowBoxToCell($c->left->type);
                $l = $this->lastValue; $lt = 'i64'; $lk = Type::KIND_CELL;
                $this->lastValue = $r; $this->lastValueType = $rt;
                $chunks[] = $this->shallowBoxToCell($c->right->type);
                $r = $this->lastValue; $rt = 'i64'; $rk = Type::KIND_CELL;
            }
        }
        // Two statically-typed ARRAYS compare BY VALUE in PHP, recursively: `==`
        // is same-count + loosely-equal values per key (order-independent),
        // `===` adds order and strictness, and ordering goes by count first. The
        // pointer-identity fallthrough at the bottom of this method answered
        // `[1,2,3] == [1,2,3]` false and ordered `$a <=> $a` as -1, which also
        // sank in_array/array_search/sort over array elements.
        if ($lk === Type::KIND_ARRAY && $rk === Type::KIND_ARRAY) {
            $eka = $this->elemChainOf($c->left->type->element);
            $ekb = $this->elemChainOf($c->right->type->element);
            if ($eka !== self::EK_NONE && $ekb !== self::EK_NONE
                && !$this->idElemMismatch($c->left->type->element, $c->right->type->element)
                && $this->chainsComparable($eka, $ekb)) {
                $this->rt->needsTaggedCompare = true;
                $lp = $l;
                if ($lt !== 'ptr') { $lp = $this->ssa->allocReg(); $chunks[] = '  ' . $lp . ' = inttoptr i64 ' . $l . " to ptr\n"; }
                $rp = $r;
                if ($rt !== 'ptr') { $rp = $this->ssa->allocReg(); $chunks[] = '  ' . $rp . ' = inttoptr i64 ' . $r . " to ptr\n"; }
                $args = '(ptr ' . $lp . ', i64 ' . $eka . ', ptr ' . $rp . ', i64 ' . $ekb . ')';
                $res = $this->ssa->allocReg();
                if ($isEq || $isNe) {
                    $fn = $strictEq ? '@__mir_array_strict_eq' : '@__mir_array_loose_eq';
                    $b1 = $this->ssa->allocReg();
                    $chunks[] = '  ' . $b1 . ' = call i1 ' . $fn . $args . "\n";
                    $chunks[] = '  ' . $res . ' = zext i1 ' . $b1 . " to i64\n";
                    if ($isNe) {
                        $neg = $this->ssa->allocReg();
                        $chunks[] = '  ' . $neg . ' = xor i64 ' . $res . ", 1\n";
                        $res = $neg;
                    }
                } else {
                    $cmp = $this->ssa->allocReg();
                    $chunks[] = '  ' . $cmp . ' = call i64 @__mir_array_compare' . $args . "\n";
                    $pr = $this->ssa->allocReg();
                    $chunks[] = '  ' . $pr . ' = icmp ' . $this->cmpPredicate($c->op) . ' i64 ' . $cmp . ", 0\n";
                    $chunks[] = '  ' . $res . ' = zext i1 ' . $pr . " to i64\n";
                }
                $this->lastValue = $res;
                $this->lastValueType = 'i64';
                return \implode('', $chunks);
            }
        }
        // A CELL compared to a RAW int/float: box the raw side so the tag-aware
        // cell-vs-cell branches below decode BOTH operands by tag. Without this
        // the fallthrough `unbox_int` reads a boxed DOUBLE's bits as an int and
        // both mis-orders (`float|false > 3`) and mis-equals (`?float == 0`), and
        // it only reached the NUMERIC-cell ordering fix — a plain `float|false`
        // cell (the bool arm demotes it to a non-numeric cell) and every eq/ne
        // slipped through. Routing through the tagged runtime is correct for any
        // payload (int/float, and a string cell keeps php's juggling). Restrict
        // to a numeric raw side so a cell-vs-array/object identity is untouched.
        //
        // An ORDERING against a STRING or BOOL takes the same road: eq/ne already
        // returned through the tagged branch above, but `$c < "\x80"` fell to
        // the raw-carrier compare and answered false for every byte — polyfill-
        // mbstring's `$s[$i] < "\x80" ? 1 : $ulenMask[…]` then stepped by 0
        // and spun forever growing the string.
        $ordJug = !$isEq && !$isNe;
        $rNum = $rk === Type::KIND_INT || $rk === Type::KIND_FLOAT
            || ($ordJug && ($rk === Type::KIND_STRING || $rk === Type::KIND_BOOL));
        $lNum = $lk === Type::KIND_INT || $lk === Type::KIND_FLOAT
            || ($ordJug && ($lk === Type::KIND_STRING || $lk === Type::KIND_BOOL));
        // An ARRAY against a cell, eq/ne: the same road, with the array tagged
        // SHALLOWLY (never rebuilt) so the runtime compares by value through its
        // hint. The carriers were compared as pointers — php-cs-fixer's
        // `$this->configuration['include'] !== $defaults` was true for equal
        // arrays and every fixer refused its own default configuration.
        // An ERASED side against an array (a bare `array` param is KIND_UNKNOWN)
        // is tagged by probing its word — an array carrier becomes an array cell
        // — and then compares by value like a cell does. The pointers were
        // compared: `$value !== array_unique($value)` was true for every list
        // (php-cs-fixer ordered_attributes refused its own `order` default).
        if (($isEq || $isNe) && $lk === Type::KIND_UNKNOWN && $rk === Type::KIND_ARRAY) {
            $this->lastValue = $l; $this->lastValueType = $lt;
            $chunks[] = $this->boxUnknownShallowIr();
            $l = $this->lastValue; $lt = 'i64'; $lk = Type::KIND_CELL;
        } elseif (($isEq || $isNe) && $rk === Type::KIND_UNKNOWN && $lk === Type::KIND_ARRAY) {
            $this->lastValue = $r; $this->lastValueType = $rt;
            $chunks[] = $this->boxUnknownShallowIr();
            $r = $this->lastValue; $rt = 'i64'; $rk = Type::KIND_CELL;
        }
        if (($isEq || $isNe) && $lk === Type::KIND_CELL && $rk === Type::KIND_ARRAY) {
            $this->lastValue = $r; $this->lastValueType = $rt;
            $chunks[] = $this->shallowBoxToCell($c->right->type);
            $r = $this->lastValue; $rt = 'i64'; $rk = Type::KIND_CELL;
        } elseif (($isEq || $isNe) && $rk === Type::KIND_CELL && $lk === Type::KIND_ARRAY) {
            $this->lastValue = $l; $this->lastValueType = $lt;
            $chunks[] = $this->shallowBoxToCell($c->left->type);
            $l = $this->lastValue; $lt = 'i64'; $lk = Type::KIND_CELL;
        }
        if ($lk === Type::KIND_CELL && $rNum) {
            $this->lastValue = $r; $this->lastValueType = $rt;
            $chunks[] = $this->boxToCell($c->right->type);
            $r = $this->lastValue; $rt = 'i64'; $rk = Type::KIND_CELL;
        } elseif ($rk === Type::KIND_CELL && $lNum) {
            $this->lastValue = $l; $this->lastValueType = $lt;
            $chunks[] = $this->boxToCell($c->left->type);
            $l = $this->lastValue; $lt = 'i64'; $lk = Type::KIND_CELL;
        }
        // Both operands are statically CELL, EQ/NE — dispatch by tag with PHP
        // juggling at runtime (`5 == "5"`, non-interned `"x" === "x"`). A raw i64
        // compare only accidentally works for canonical-repr ints / interned
        // strings; it misses int-vs-numeric-string and non-interned strings.
        if (($isEq || $isNe)
            && $lk === Type::KIND_CELL && $rk === Type::KIND_CELL) {
            $this->rt->needsTaggedEq = true;
            $this->rt->needsTagged = true;
            $this->rt->needsTaggedToFloat = true;
            $li = $l;
            if ($lt === 'ptr') { $li = $this->ssa->allocReg(); $chunks[] = '  ' . $li . ' = ptrtoint ptr ' . $l . " to i64\n"; }
            $ri = $r;
            if ($rt === 'ptr') { $ri = $this->ssa->allocReg(); $chunks[] = '  ' . $ri . ' = ptrtoint ptr ' . $r . " to i64\n"; }
            $fn = $strictEq ? '@__manticore_tagged_strict_eq' : '@__manticore_tagged_loose_eq';
            $eq = $this->ssa->allocReg();
            $chunks[] = '  ' . $eq . ' = call i64 ' . $fn . '(i64 ' . $li . ', i64 ' . $ri . ")\n";
            $res = $eq;
            if ($isNe) {
                $res = $this->ssa->allocReg();
                $chunks[] = '  ' . $res . ' = xor i64 ' . $eq . ", 1\n";
            }
            $this->lastValue = $res;
            $this->lastValueType = 'i64';
            return \implode('', $chunks);
        }
        // Both operands are statically CELL (guaranteed NaN-boxed) in an ORDERING
        // compare — their runtime types (string / int / float) are only known at
        // runtime, so dispatch by tag: string→strcmp, else numeric. Without this a
        // string cell orders by raw pointer bits (sorting array_keys / an erased
        // mixed array). Eq/ne keep the existing tag/carrier paths above.
        if (!$isEq && !$isNe
            && $lk === Type::KIND_CELL && $rk === Type::KIND_CELL) {
            $this->rt->needsTaggedCompare = true;
            $this->rt->needsTagged = true;
            $this->rt->needsTaggedToFloat = true;
            $this->rt->needsStrcmp = true;
            $li = $l;
            if ($lt === 'ptr') { $li = $this->ssa->allocReg(); $chunks[] = '  ' . $li . ' = ptrtoint ptr ' . $l . " to i64\n"; }
            $ri = $r;
            if ($rt === 'ptr') { $ri = $this->ssa->allocReg(); $chunks[] = '  ' . $ri . ' = ptrtoint ptr ' . $r . " to i64\n"; }
            $cmp = $this->ssa->allocReg();
            $sw = $this->orderSwaps($c->op);
            $chunks[] = '  ' . $cmp . ' = call i64 @__manticore_tagged_compare(i64 '
                  . ($sw ? $ri : $li) . ', i64 ' . ($sw ? $li : $ri) . ")\n";
            $chunks[] = $this->orderedFromCmpIr($cmp, $c->op);
            return \implode('', $chunks);
        }
        // A NUMERIC cell (int|float) ordered against a RAW int carries either a
        // boxed int or a raw DOUBLE. The unbox_int below would read a double's
        // bits as an int and order it wrongly (`f(7.5) < 5` answered TRUE). Box
        // the raw side and let the tagged runtime order them by tag. (Cell-vs-cell
        // already returned through the tagged_compare branch above, which is why
        // only the mixed pairing was broken.)
        if (!$isEq && !$isNe) {
            $lNumCell = $c->left->type->isNumericCell();
            $rNumCell = $c->right->type->isNumericCell();
            $lRawNum = $lk === Type::KIND_INT || $lk === Type::KIND_FLOAT;
            $rRawNum = $rk === Type::KIND_INT || $rk === Type::KIND_FLOAT;
            if (($lNumCell && $rRawNum) || ($rNumCell && $lRawNum)) {
                $this->rt->needsTaggedCompare = true;
                $this->rt->needsTagged = true;
                $this->rt->needsTaggedToFloat = true;
                $this->rt->needsStrtod = true;
                $this->rt->needsStrcmp = true;
                if ($lRawNum) {
                    $this->lastValue = $l; $this->lastValueType = $lt;
                    $chunks[] = $this->boxToCell($c->left->type);
                    $l = $this->lastValue; $lt = 'i64';
                }
                if ($rRawNum) {
                    $this->lastValue = $r; $this->lastValueType = $rt;
                    $chunks[] = $this->boxToCell($c->right->type);
                    $r = $this->lastValue; $rt = 'i64';
                }
                $li = $l;
                if ($lt === 'ptr') { $li = $this->ssa->allocReg(); $chunks[] = '  ' . $li . ' = ptrtoint ptr ' . $l . " to i64\n"; }
                $ri = $r;
                if ($rt === 'ptr') { $ri = $this->ssa->allocReg(); $chunks[] = '  ' . $ri . ' = ptrtoint ptr ' . $r . " to i64\n"; }
                $cmp = $this->ssa->allocReg();
                $sw = $this->orderSwaps($c->op);
                $chunks[] = '  ' . $cmp . ' = call i64 @__manticore_tagged_compare(i64 '
                      . ($sw ? $ri : $li) . ', i64 ' . ($sw ? $li : $ri) . ")\n";
                $chunks[] = $this->orderedFromCmpIr($cmp, $c->op);
                return \implode('', $chunks);
            }
        }

        // An ORDERING with a bool on exactly one side compares two BOOLS:
        // `true < 5` is false (both true), `false < -3` is true. The raw
        // carriers ordered the number instead. (eq/ne took the tagged table.)
        if (!$isEq && !$isNe && (($lk === Type::KIND_BOOL) !== ($rk === Type::KIND_BOOL))
            && isset($rawScalar[$lk]) && isset($rawScalar[$rk])) {
            $chunks[] = $this->spaceshipBoolWord($l, $lt, $lk);
            $l = $this->lastValue; $lt = 'i64';
            $chunks[] = $this->spaceshipBoolWord($r, $rt, $rk);
            $r = $this->lastValue; $rt = 'i64';
            $lk = Type::KIND_BOOL;
            $rk = Type::KIND_BOOL;
        }
        return $this->emitNumericCmpTail($c, \implode('', $chunks), $l, $r, $lt, $rt, $lk, $rk, $isEq, $isNe);
    }
    /**
     * The ONLY way to reach stdout from codegen.
     *
     * Every `emitOut*` below sets `needsOutBuf` itself, so a site that emits a
     * call can never forget to demand the definition — and the reverse failure
     * is the dangerous one: `tools/link_stubs.sh` turns an unresolved symbol
     * into a `return 0` stub, so a missing funnel would silently swallow the
     * program's entire output rather than fail the link.
     */
    private function emitOutWrite(string $ptr, string $len): string
    {
        $this->rt->needsOutBuf = true;
        return '  call void @__mir_out_write(ptr ' . $ptr . ', i64 ' . $len . ")\n";
    }

    /** A headered string, whole — binary-safe and null-safe. */
    private function emitOutStr(string $ptr): string
    {
        $this->rt->needsOutBuf = true;
        return '  call void @__mir_out_str(ptr ' . $ptr . ")\n";
    }

    private function emitOutInt(string $v): string
    {
        $this->rt->needsOutBuf = true;
        return '  call void @__mir_out_int(i64 ' . $v . ")\n";
    }

    private function emitOutBool(string $v): string
    {
        $this->rt->needsOutBuf = true;
        return '  call void @__mir_out_bool(i64 ' . $v . ")\n";
    }

    /** Owns the formatter's temp: renders, writes, releases. */
    private function emitOutFloat(string $d): string
    {
        $this->rt->needsOutBuf = true;
        $this->rt->needsFloatStr = true;
        $this->rt->needsStrRc = true;
        return '  call void @__mir_out_float(double ' . $d . ")\n";
    }

    /**
     * Drain stdout's stdio buffer.
     *
     * Needed before anything that writes fd 2 directly (a diagnostic, the
     * uncaught-exception line) or hands the fd to another process (fork/exec):
     * those bypass the stream, so without this they overtake output that came
     * first. `echo` used to be an unbuffered `write(1, …)` and self-ordered.
     */
    private function emitOutFlush(): string
    {
        $this->rt->needsOutBuf = true;
        return "  call void @__mir_out_flush()\n";
    }

    /** An interned literal — its length is known here, so no strlen at runtime. */
    private function emitOutLit(string $text): string
    {
        $ptr = $this->strLitId($this->pool->intern($text));
        return $this->emitOutWrite($ptr, (string)\strlen($text));
    }

    private function emitEcho(Echo_ $n): string
    {
        $out = '';
        foreach ($n->exprs as $e) {
            $out .= $this->emitEchoOne($e);
        }
        return $out;
    }

    /**
     * `echo` of a NaN-boxed cell: an object cell goes through its `__toString`,
     * everything else through the tag dispatch.
     *
     * `@__manticore_echo_tagged` is a single external body in the central core
     * and knows no user class, exactly like `@__manticore_tagged_to_str` — so an
     * object cell rendered its tagged word (`echo $sxe->db->host` printed
     * 4383413368). The object arm is branched HERE, where the module knows
     * whether it generated `__mir_obj_to_str`. {@see coerceCellToStr}
     */
    private function emitEchoCellIr(string $v): string
    {
        $this->rt->needsTaggedEcho = true;
        if (!$this->hasObjToStr) {
            return '  call void @__manticore_echo_tagged(i64 ' . $v . ")\n";
        }
        $isBox = $this->ssa->allocReg();
        $out = '  ' . $isBox . ' = icmp ugt i64 ' . $v . ", -4503599627370496\n";
        $ts = $this->ssa->allocReg();
        $out .= '  ' . $ts . ' = lshr i64 ' . $v . ", 48\n";
        $nib = $this->ssa->allocReg();
        $out .= '  ' . $nib . ' = and i64 ' . $ts . ", 15\n";
        $isObjNib = $this->ssa->allocReg();
        $out .= '  ' . $isObjNib . ' = icmp eq i64 ' . $nib . ", 8\n";
        $isObj = $this->ssa->allocReg();
        $out .= '  ' . $isObj . ' = and i1 ' . $isBox . ', ' . $isObjNib . "\n";
        $objL = $this->ssa->allocLabel('eco.obj');
        $scaL = $this->ssa->allocLabel('eco.scalar');
        $endL = $this->ssa->allocLabel('eco.end');
        $out .= '  br i1 ' . $isObj . ', label %' . $objL . ', label %' . $scaL . "\n";
        $out .= $objL . ":\n";
        $os = $this->ssa->allocReg();
        $out .= $this->objToStrCallIr($v, $os);
        $out .= $this->emitOutStr($os);
        $out .= '  br label %' . $endL . "\n";
        $out .= $scaL . ":\n";
        $out .= '  call void @__manticore_echo_tagged(i64 ' . $v . ")\n";
        $out .= '  br label %' . $endL . "\n";
        $out .= $endL . ":\n";
        return $out;
    }

    /**
     * One `echo` operand. Split out of {@see emitEcho} because `print` is the
     * same thing with a value — {@see EmitLlvmBuiltins::biPrint} emits this and
     * then yields int 1.
     */
    private function emitEchoOne(Node $e): string
    {
        $out = $this->emitNode($e);
        $kind = $e->type->kind;
        // Stringable object → __toString, then print as a string.
        $ts = $this->toStringClassOf($e);
        $us = $ts === '' && $kind === Type::KIND_UNION ? $this->emitUnionToString($e->type) : '';
        if ($us !== '') {
            $out .= $us;
            $kind = Type::KIND_STRING;
        } elseif ($ts !== '') {
            $out .= $this->emitToStringCall($ts, $this->staticClassOf($e));
            $kind = Type::KIND_STRING;
        } else {
            $noStr = $this->objectWithoutToStringIr($e);
            if ($noStr !== null) {
                return $out . $noStr . $this->emitOutStr($this->lastValue);
            }
        }
        // A NaN-boxed cell (e.g. `int|false` from strpos) dispatches
        // on its tag at runtime — int prints decimal, false / null
        // print nothing, matching PHP echo.
        if ($kind === Type::KIND_CELL) {
            $out .= $this->coerceToI64();
            $cv = $this->lastValue;
            $out .= $this->emitEchoCellIr($cv);
            // `echo json_encode($v);` — a fresh cell temp is dead once printed,
            // the same sentence the string arm below has always carried.
            if ($this->isFreshCellTemp($e)) { $out .= $this->rcReleaseReg($cv, 'cell'); }
            return $out;
        }
        // An ERASED operand may carry a boxed cell or a raw i64, and the
        // integer render at the bottom printed the tagged word itself —
        // `echo $namespace['id']` over an erased array printed
        // "-3377695414385432" where the name belonged. Same decision the
        // concat path makes ({@see coerceToStr}), one branch: NaN-boxed goes
        // to the tag dispatch, anything else keeps the integer rendering.
        if ($kind === Type::KIND_UNKNOWN) {
            $out .= $this->coerceToI64();
            $this->rt->needsTaggedEcho = true;
            $v = $this->lastValue;
            $isBox = $this->ssa->allocReg();
            $out .= '  ' . $isBox . ' = icmp ugt i64 ' . $v . ", -4503599627370496\n";
            $boxL = $this->ssa->allocLabel('ec.box');
            $rawL = $this->ssa->allocLabel('ec.raw');
            $endL = $this->ssa->allocLabel('ec.end');
            $out .= '  br i1 ' . $isBox . ', label %' . $boxL . ', label %' . $rawL . "\n";
            $out .= $boxL . ":\n";
            $out .= $this->emitEchoCellIr($v);
            $out .= '  br label %' . $endL . "\n";
            $out .= $rawL . ":\n";
            $out .= $this->emitOutInt($v);
            $out .= '  br label %' . $endL . "\n";
            $out .= $endL . ":\n";
            return $out;
        }
        // PHP `echo` of a bool prints "1" for true and "" (nothing) for
        // false — NOT "0".
        if ($kind === Type::KIND_BOOL) {
            $out .= $this->coerceToI64();
            return $out . $this->emitOutBool($this->lastValue);
        }
        if ($kind === Type::KIND_FLOAT) {
            // Rendered by __mir_float_to_str, not "%.14g": PHP's `echo`
            // scientific form is "1.0E+20", which C's %g ("1e+20") is not.
            $out .= $this->coerceTo('double');
            return $out . $this->emitOutFloat($this->lastValue);
        }
        if ($kind === Type::KIND_STRING) {
            $out .= $this->coerceToPtr();
            $sp = $this->lastValue;
            // PHP echo is BINARY-SAFE, and so is the funnel: __mir_out_str
            // measures len@-16 rather than scanning for a NUL, so a string
            // holding an image or a protocol frame survives whole. It is also
            // null-safe — a null `?string` echoes "" — so the explicit
            // empty-string select the write path used to need is gone.
            $out .= $this->emitOutStr($sp);
            // A fresh string temp (`echo $a . $b`) is dead after printing.
            return $out . $this->freeStrTemp($e, $sp);
        }
        $out .= $this->coerceToI64();
        return $out . $this->emitOutInt($this->lastValue);
    }

    /**
     * Unbox a just-emitted tagged-cell arg when the callee param is a raw
     * scalar (bool/int). A heterogeneous assoc (`['static' => false, ...]`)
     * stores its values boxed, so reading one yields a cell; passed to a
     * `bool`/`int` param it would otherwise carry the tag bits (a boxed
     * `false` is non-zero → reads truthy). Returns IR; updates lastValue.
     * `$mask` is the callee's per-param type table; `$pi` the param index.
     *
     * `$ahmask` marks params declared bare `array`. That hint lowers to
     * KIND_UNKNOWN, so there is no target repr to unbox to — but the callee
     * reads the slot as a raw buffer pointer, so the tag has to come off all the
     * same. symfony reaches `getNumberOfColumns(array $row)` with a cell element
     * of `$this->rows`, and count() then walked the tag bits.
     *
     * @param array<int, bool> $ahmask
     */
    /** The string {@see unboxCellArg} rendered from a scalar arg, or ''. */
    private string $scalarStrArgTemp = '';

    /** Hand the caller the rendered-scalar temp to free after the call. */
    private function takeScalarStrArgTemp(): bool
    {
        $t = $this->scalarStrArgTemp !== '';
        $this->scalarStrArgTemp = '';
        return $t;
    }

    private bool $collectCellStrOwn = false;
    private string $cellStrOwn = '';

    /** i64 reg of the fresh string a cell→string arg unbox rendered, or ''. */
    private function takeCellStrArgOwn(): string
    {
        $o = $this->cellStrOwn;
        $this->cellStrOwn = '';
        return $o;
    }

    /** {@see \Compile\Mir\Call::$objArgHeads} for the argument being unboxed, or ''. */
    private string $objArgHead = '';

    /**
     * A method called on a CELL that holds a tagged int / string / bool is php's Error
     * (`Call to a member function m() on false`), through {@see emitObjArgGuard}.
     * lastValue is left as it was.
     */
    private function emitRecvGuard(string $method, string $v): string
    {
        $this->lastValue = $v;
        $this->lastValueType = 'i64';
        return $this->emitObjArgGuard('Call to a member function ' . $method . '() on ', '', 'Error');
    }

    /**
     * A site's TypeError / Error texts as one `private constant [n x ptr]` of immortal string
     * literals, named by content so every site with the same texts shares it. The cold helpers
     * pick one by the value's kind: the thrown message is the literal the inline raise used.
     * @param string[] $msgs
     */
    private function coerceMsgTable(array $msgs): string
    {
        $ptrs = [];
        foreach ($msgs as $m) { $ptrs[] = 'ptr ' . $this->litStr($m); }
        $init = '[' . (string)\count($ptrs) . ' x ptr] [' . \implode(', ', $ptrs) . ']';
        $sym = $this->litTableSym('@.coem.', $init);
        if ($sym[1]) {
            $this->litTableBodies .= $sym[0] . ' = private unnamed_addr constant ' . $init . ", align 8\n";
        }
        return $sym[0];
    }

    /**
     * The module's cold raise of {@see emitObjArgGuard}: `$cls(msgs[int|string|false|true])` through
     * the same raise helper the inline guard used, so the thrown object (file, line, trace) is the
     * one it built. '' when `$cls` has no raise helper.
     */
    private function tagFailHelper(string $cls): string
    {
        $raise = $this->raiseHelper($cls);
        if ($raise === '') { return ''; }
        $sym = '@' . $this->mirHelperSym('__mc_tag_fail.' . $this->mangle($cls));
        if (isset($this->dynamicMethodHelpers['tagfail:' . $cls])) { return $sym; }
        $this->rt->needsTagged = true;
        $tag = $this->rt->needsRefCells
            ? "  %t = call i64 @__manticore_tag(i64 %v)\n"
            : "  %istag = icmp ugt i64 %v, " . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n"
                . "  %sh = lshr i64 %v, 48\n  %nr = and i64 %sh, 15\n  %is5 = icmp eq i64 %nr, 5\n"
                . "  %n = select i1 %is5, i64 1, i64 %nr\n  %t = select i1 %istag, i64 %n, i64 6\n";
        $this->dynamicMethodHelpers['tagfail:' . $cls] = 'define internal void ' . $sym . "(i64 %v, ptr %msgs) noinline cold {\nentry:\n"
            . $tag
            . "  %isI = icmp eq i64 %t, 1\n  %isS = icmp eq i64 %t, 4\n  %bit = and i64 %v, 1\n"
            . "  %bi = add i64 %bit, 2\n  %si = select i1 %isS, i64 1, i64 %bi\n  %ix = select i1 %isI, i64 0, i64 %si\n"
            . "  %g = getelementptr inbounds ptr, ptr %msgs, i64 %ix\n  %m = load ptr, ptr %g\n  %mi = ptrtoint ptr %m to i64\n"
            . '  call void ' . $raise . "(i64 %mi, i64 0)\n  ret void\n}\n\n";
        return $sym;
    }

    /**
     * The module's cell → `int` coercion: `@__mc_co_int_m…(i64 v, ptr msgs)`, `msgs` the site's
     * [null, array, string] TypeError texts ({@see coerceMsgTable}). The int tag is the inline fast
     * path; anything else goes to the cold half, which throws through the TypeError raise helper or
     * converts as `__manticore_cell_to_int_arg` does. Inline, the three-arm raise was ~1 KB of IR
     * per site. '' when TypeError has no raise helper (the caller keeps its inline form).
     */
    private function coIntHelper(): string
    {
        $raise = $this->raiseHelper('TypeError');
        if ($raise === '') { return ''; }
        $sym = '@' . $this->mirHelperSym('__mc_co_int');
        if (isset($this->dynamicMethodHelpers['coint'])) { return $sym; }
        $slow = '@' . $this->mirHelperSym('__mc_co_int_slow');
        $this->rt->needsTaggedToFloat = true;
        $this->dynamicMethodHelpers['coint'] = 'define internal i64 ' . $sym . "(i64 %v, ptr %msgs) alwaysinline {\nentry:\n"
            . "  %hi = lshr i64 %v, 48\n  %isint = icmp eq i64 %hi, 65521\n  br i1 %isint, label %fast, label %slow\n"
            . "fast:\n  %s = shl i64 %v, 16\n  %r = ashr i64 %s, 16\n  ret i64 %r\n"
            . 'slow:' . "\n  %x = call i64 " . $slow . "(i64 %v, ptr %msgs)\n  ret i64 %x\n}\n\n"
            . 'define internal i64 ' . $slow . "(i64 %v, ptr %msgs) noinline cold {\nentry:\n"
            . "  %istag = icmp ugt i64 %v, " . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n  br i1 %istag, label %tagged, label %untag\n"
            // an untagged word with exponent bits is a double (a boxed denormal decodes too): php's int sink
            // (`__mir_float_int_sink`, msgs[3] its TypeError); exponent 0 keeps the plain unbox (a raw int word)
            . "untag:\n  %ex = and i64 %v, 9218868437227405312\n  %isd = icmp ne i64 %ex, 0\n  br i1 %isd, label %dbl, label %conv\n"
            . "dbl:\n  %d = call double @__manticore_tagged_to_double(i64 %v)\n  %db = bitcast double %d to i64\n"
            . "  %fg = getelementptr inbounds ptr, ptr %msgs, i64 3\n  %fm = load ptr, ptr %fg\n  %fmi = ptrtoint ptr %fm to i64\n"
            . "  %fi = call i64 @manticore___mir_float_int_sink(i64 %db, i64 %fmi)\n  ret i64 %fi\n"
            . "tagged:\n  %bad = call i32 @__manticore_cell_int_bad_slow(i64 %v)\n  %ok = icmp eq i32 %bad, 0\n  br i1 %ok, label %conv, label %raise\n"
            . "conv:\n  %c = call i64 @__manticore_cell_to_int_arg_slow(i64 %v)\n  ret i64 %c\n"
            . "raise:\n  %b1 = sub i32 %bad, 1\n  %ix = zext i32 %b1 to i64\n"
            . "  %g = getelementptr inbounds ptr, ptr %msgs, i64 %ix\n  %m = load ptr, ptr %g\n  %mi = ptrtoint ptr %m to i64\n"
            . '  call void ' . $raise . "(i64 %mi, i64 0)\n  ret i64 0\n}\n\n";
        return $sym;
    }

    /** {@see emitRecvGuard}'s test: the word is tagged int (or bigint), string or bool. */
    private function recvBadRuntime(): string
    {
        $o = "\ndefine i1 @__mc_recv_bad(i64 %v) alwaysinline {\nentry:\n";
        if ($this->rt->needsRefCells) {
            $o .= "  %t = call i64 @__manticore_tag(i64 %v)\n";
        } else {
            $o .= "  %istag = icmp ugt i64 %v, " . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n"
                . "  %s = lshr i64 %v, 48\n  %nr = and i64 %s, 15\n  %is5 = icmp eq i64 %nr, 5\n"
                . "  %n = select i1 %is5, i64 1, i64 %nr\n  %t = select i1 %istag, i64 %n, i64 6\n";
        }
        return $o . "  %i = icmp eq i64 %t, 1\n  %st = icmp eq i64 %t, 4\n  %b = icmp eq i64 %t, 2\n"
            . "  %o = or i1 %i, %st\n  %r = or i1 %o, %b\n  ret i1 %r\n}\n";
    }

    /**
     * A CELL word reaching a class-typed param that is tagged int / bool / string is php's TypeError
     * (`false given`): without it the unbox masked the tag off and the callee read a null object.
     * Only TAGGED words are judged — an untagged word may be a raw object pointer the claim never boxed.
     * One shared tag test and a cold call to {@see tagFailHelper} with the four messages as a
     * constant table: inline, the test, the literals and the raise were ~1.1 KB of IR per site.
     */
    private function emitObjArgGuard(string $head, string $given = ' given', string $cls = 'TypeError'): string
    {
        $fn = $this->tagFailHelper($cls);
        if ($fn === '') { return $this->emitObjArgGuardInline($head, $given, $cls); }
        $v = $this->lastValue;
        $this->rt->needsRecvBad = true;
        $this->rt->needsTagged = true;
        $tbl = $this->coerceMsgTable([$head . 'int' . $given, $head . 'string' . $given, $head . 'false' . $given, $head . 'true' . $given]);
        $bad = $this->ssa->allocReg();
        $fail = $this->ssa->allocLabel('tag.bad');
        $ok = $this->ssa->allocLabel('tag.ok');
        return '  ' . $bad . ' = call i1 @__mc_recv_bad(i64 ' . $v . ")\n"
            . '  br i1 ' . $bad . ', label %' . $fail . ', label %' . $ok . "\n" . $fail . ":\n"
            . '  call void ' . $fn . '(i64 ' . $v . ', ptr ' . $tbl . ")\n"
            . "  unreachable\n" . $ok . ":\n";
    }

    private function emitObjArgGuardInline(string $head, string $given, string $cls): string
    {
        $v = $this->lastValue;
        $vt = $this->lastValueType;
        $out = $this->cellTagIr($v);
        $tag = $this->cellTagReg;
        $arms = [];
        foreach ([[1, 'int'], [4, 'string']] as $tn) {
            $c = $this->ssa->allocReg();
            $out .= '  ' . $c . ' = icmp eq i64 ' . $tag . ', ' . (string)$tn[0] . "\n";
            $arms[] = [$c, $head . $tn[1] . $given];
        }
        $isB = $this->ssa->allocReg();
        $bit = $this->ssa->allocReg();
        $f = $this->ssa->allocReg();
        $t = $this->ssa->allocReg();
        $isF = $this->ssa->allocReg();
        $isT = $this->ssa->allocReg();
        $out .= '  ' . $isB . ' = icmp eq i64 ' . $tag . ", 2\n";
        $out .= '  ' . $bit . ' = and i64 ' . $v . ", 1\n";
        $out .= '  ' . $f . ' = icmp eq i64 ' . $bit . ", 0\n";
        $out .= '  ' . $t . ' = icmp eq i64 ' . $bit . ", 1\n";
        $out .= '  ' . $isF . ' = and i1 ' . $isB . ', ' . $f . "\n";
        $out .= '  ' . $isT . ' = and i1 ' . $isB . ', ' . $t . "\n";
        $arms[] = [$isF, $head . 'false' . $given];
        $arms[] = [$isT, $head . 'true' . $given];
        $out .= $this->emitColdRaise($arms, $cls);
        $this->lastValue = $v;
        $this->lastValueType = $vt;
        return $out;
    }

    /**
     * Throw `$cls` with the message of the first arm whose i1 holds, as ONE cold
     * block per site: the message is a `select` over the arms' literals and the
     * raise is a single call. One {@see emitThrowIf} per arm was a branch, a raise
     * and a dead block each — the per-kind guards were ~5% of the Laravel IR.
     * Falls back to per-arm throws when `$cls` has no raise helper.
     * @param list<array{0: string, 1: string}> $arms [i1 register, message]
     */
    private function emitColdRaise(array $arms, string $cls): string
    {
        $raise = $this->raiseHelper($cls);
        if ($raise === '' || \count($arms) < 2) {
            $out = '';
            foreach ($arms as $a) { $out .= $this->emitThrowIf($a[0], $cls, $a[1]); }
            return $out;
        }
        $saved = $this->lastValue;
        $savedT = $this->lastValueType;
        $any = $arms[0][0];
        $out = '';
        for ($i = 1; $i < \count($arms); $i++) {
            $o = $this->ssa->allocReg();
            $out .= '  ' . $o . ' = or i1 ' . $any . ', ' . $arms[$i][0] . "\n";
            $any = $o;
        }
        $thr = $this->ssa->allocLabel('arith.throw');
        $ok = $this->ssa->allocLabel('arith.ok');
        $out .= '  br i1 ' . $any . ', label %' . $thr . ', label %' . $ok . "\n" . $thr . ":\n";
        $msgs = [];
        foreach ($arms as $a) {
            $out .= $this->emitNode(new \Compile\Mir\StringConst($a[1], Type::string_()));
            $out .= $this->coerceToI64();
            $msgs[] = $this->lastValue;
        }
        $msg = $msgs[\count($msgs) - 1];
        for ($i = \count($arms) - 2; $i >= 0; $i--) {
            $s = $this->ssa->allocReg();
            $out .= '  ' . $s . ' = select i1 ' . $arms[$i][0] . ', i64 ' . $msgs[$i] . ', i64 ' . $msg . "\n";
            $msg = $s;
        }
        $out .= '  call void ' . $raise . '(i64 ' . $msg . ", i64 0)\n  unreachable\n" . $ok . ":\n";
        $this->lastValue = $saved;
        $this->lastValueType = $savedT;
        return $out;
    }

    /**
     * @param Type[] $ptypes
     * @param bool[] $ahmask
     */
    private function unboxCellArg(Node $a, array $ptypes, int $pi, array $ahmask = []): string
    {
        $this->cellStrOwn = '';
        $ak = $a->type->kind;
        $pt = $ptypes[$pi] ?? null;
        // The call-argument cell sink: `$pt` is the PARAMETER's declared type
        // (`$ptypes[$pi]`), never the argument expression's own type — the
        // same hazard InferNodes creates at every store sink. `$this->
        // lastValue` at this point is still whatever the caller emitted for
        // `$a` (emitNode + the float/coerceToI64 fixups run before this
        // function is called), so the check runs before any unboxing below
        // touches it. A variadic tail or an unresolved dynamic callee reaches
        // here with no parameter type at all — genuinely indeterminate, not
        // "checked and not cell" — so it counts `unchecked` rather than guess.
        if ($pt !== null) {
            $this->checkCellSink('call_arg', $pt, $a, $a);
        } else {
            $this->checkCellSinkUnchecked();
        }
        // An ERASED arg counts too: a foreach over a bare-`array` param yields
        // its elements unknown-typed, and symfony passes one straight on to
        // `getNumberOfColumns(array $row)`. Masking is a no-op on a raw pointer
        // — every userspace address fits the 48 payload bits — so the boxed and
        // raw shapes can share one path.
        if ($pt !== null && ($ahmask[$pi] ?? false) && $pt->kind === Type::KIND_UNKNOWN
            && ($ak === Type::KIND_CELL || $ak === Type::KIND_UNKNOWN)) {
            return $this->unboxCellToType(Type::vec(Type::unknown())) . $this->coerceToI64();
        }
        // The same for an erased arg reaching a POINTER-shaped param. An element
        // read out of an erased container comes back boxed, and the callee reads
        // its slot as a raw pointer: symfony's `Helper::width($name)`, where
        // `$name` is an element of an erased `$namespace['commands']`, handed
        // preg_match a tag-4 word and it dereferenced the tag bits.
        // Only the kinds whose unbox is the IDENTITY on an already-raw value
        // qualify — a string strips to its payload (and a scalar tag renders),
        // an array/vec/assoc masks 48 bits, and every userspace address fits
        // those. int/bool/float must NOT be listed: unboxing a raw one corrupts
        // it. Objects are out too — an ENUM cell unboxes to an ordinal, which is
        // not the identity on a raw one.
        if ($pt !== null && $ak === Type::KIND_UNKNOWN
            && ($pt->kind === Type::KIND_STRING || $pt->isArray())) {
            return $this->unboxCellToType($pt) . $this->coerceToI64();
        }
        // A SCALAR bound to a string param is rendered, as php does in coercive
        // mode (`str_pad($bar->getProgress(), …)`, `strtoupper(5)`): the raw
        // integer crossed as a string POINTER. The fresh text is the caller's
        // to free after the call ({@see takeScalarStrArgTemp}).
        // Only a DIRECT call to a known PHP function renders ({@see
        // $argsRenderScalars}): a method / invoke site argues against the
        // FALLBACK's params, not the callee's, and an FFI binding's `string`
        // param takes a raw ADDRESS the stdlib holds as an int.
        if ($pt !== null && $pt->kind === Type::KIND_STRING && $this->argsRenderScalars
            && ($ak === Type::KIND_INT || $ak === Type::KIND_FLOAT || $ak === Type::KIND_BOOL)) {
            $out = '';
            if ($ak === Type::KIND_FLOAT && $this->lastValueType === 'i64') {
                $d = $this->ssa->allocReg();
                $out .= '  ' . $d . ' = bitcast i64 ' . $this->lastValue . " to double\n";
                $this->lastValue = $d;
                $this->lastValueType = 'double';
            }
            $out .= $this->coerceToStr($a, false);
            $out .= $this->coerceToI64();
            $this->scalarStrArgTemp = $this->lastValue;
            return $out;
        }
        if ($ak !== Type::KIND_CELL) { return $this->nestedArgConform($a->type, $pt); }
        if ($pt === null) { return ''; }
        $out = $this->objArgHead !== '' && $pt->kind === Type::KIND_OBJ && !$this->isEnumType($pt)
            ? $this->emitObjArgGuard($this->objArgHead) : '';
        $this->collectCellStrOwn = true;
        $out .= $this->unboxCellToType($pt);
        $this->collectCellStrOwn = false;
        $out .= $this->nestedArgConform($a->type, $pt);
        // ABI: every arg crosses as i64. A FLOAT param is the one unboxing that
        // leaves a `double` behind (the tag has to be read to get a real value
        // out of the cell) — carry it over as its bit pattern, or the call site
        // emits `i64 %d` for a double-typed register and clang rejects the
        // module. Every other kind already leaves an i64 and this is a no-op.
        return $out . $this->coerceToI64();
    }

    /**
     * An array argument whose INNER buffers the caller cannot vouch for (its
     * element is erased or a cell, at the outer or the nested level) bound to a
     * param claiming a concrete nested element — `@param array<string, bool[]>`
     * fed an `assoc[string, unknown]` built from boxed reads: the callee reads
     * the inner words raw, and a boxed `false` is true. Conform the argument to
     * the claim in place, both levels ({@see \Compile\Runtime\UnifiedArrayRuntime::emitArrayConform},
     * a no-op on a buffer not hinted CELL), as a typed return already is. One
     * level is the existing call-binding rebuild's; this is the level below.
     * lastValue (the array word) is left as it was.
     */
    private function nestedArgConform(Type $at, ?Type $pt): string
    {
        if ($pt === null || !$at->isArray() || $at->isShape()) { return ''; }
        if ((!$pt->isVec() && !$pt->isAssoc()) || $pt->isShape()) { return ''; }
        $el = $pt->element;
        if ($el === null || (!$el->isVec() && !$el->isAssoc()) || $el->isShape() || $el->element === null) { return ''; }
        $outerCode = $this->elementHintCodeForType($el);
        $innerCode = $this->elementHintCodeForType($el->element);
        if ($outerCode === null || $innerCode === null
            || $innerCode === \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) { return ''; }
        $ae = $at->element;
        $loose = static fn (?Type $t): bool => $t === null || $t->kind === Type::KIND_UNKNOWN || $t->kind === Type::KIND_CELL;
        if (!$loose($ae) && !($ae->isArray() && $loose($ae->element))) { return ''; }
        $sv = $this->lastValue;
        $st = $this->lastValueType;
        $out = $this->coerceToI64();
        $w = $this->ssa->allocReg();
        $out .= '  ' . $w . ' = and i64 ' . $this->lastValue . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $w . " to ptr\n";
        $out .= '  call void @__mir_array_conform(ptr ' . $p . ', i64 ' . (string)$outerCode . ")\n";
        $out .= '  call void @__mir_array_conform_inner(ptr ' . $p . ', i64 ' . (string)$innerCode . ")\n";
        $this->lastValue = $sv;
        $this->lastValueType = $st;
        return $out;
    }

    /**
     * Unbox the cell currently in lastValue (i64) to the representation a
     * concrete target type `$pt` expects: bool → `& 1`, int → unbox_int,
     * array/string/object/closure → strip the NaN tag to the payload pointer. Any other
     * kind (cell/float/unknown/…) is left as-is. Used at every cell→concrete
     * boundary (call arg, `return`): a cell carries tag bits a typed consumer
     * would mis-read (a boxed `false` is non-zero → truthy; a boxed array
     * inttoptr's the tagged bits → fault).
     */
    private bool $intGuardOff = false;
    /** `f(): Argument #N ($p) ` while a by-ref scratch unboxes the INPUT of a user function's typed parameter, else ''. */
    private string $unboxArgCtx = '';
    /** "Class::$prop" while a typed-property store unboxes, else ''. */
    private string $unboxPropCtx = '';

    private function unboxCellToType(Type $pt): string
    {
        // See through a reference before decoding it. This is the single most
        // reused typed decoder in the tree, so it is where the read seam earns
        // the most: the call arg, the `return`, the by-ref store plants and the
        // element paths all arrive here. A WRAPPER rather than a prologue inside
        // the body, because the body has a dozen returns and a prologue that has
        // to be threaded through every one of them is a missed arm waiting to
        // happen — the failure this epic is built to avoid.
        //
        // Gated: a program that holds no reference emits exactly the IR it did
        // before, byte for byte.
        if (!$this->rt->needsRefCells) { return $this->unboxCellToTypeRaw($pt); }
        $this->rt->needsTagged = true;
        $dr = $this->ssa->allocReg();
        $pre = '  ' . $dr . ' = call i64 @__manticore_deref(i64 ' . $this->lastValue . ")\n";
        $this->propagateCellProvenance($this->lastValue, $dr);
        $this->lastValue = $dr;
        $this->lastValueType = 'i64';
        return $pre . $this->unboxCellToTypeRaw($pt);
    }

    /** {@see unboxCellToType} with no reference deref — its body. */
    private function unboxCellToTypeRaw(Type $pt): string
    {
        $pk = $pt->kind;
        if ($pk === Type::KIND_BOOL) {
            $r = $this->ssa->allocReg();
            $out = '  ' . $r . ' = and i64 ' . $this->lastValue . ", 1\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($pk === Type::KIND_INT) {
            $this->rt->needsCellToIntArg = true;
            $this->rt->needsStrtol = true;
            $keep = $this->lastValue;
            $out = '';
            $co = $this->intGuardOff ? '' : $this->coIntHelper();
            if ($co !== '') {
                $msgs = [];
                foreach (['null', 'array', 'string', 'float'] as $given) {
                    $msgs[] = $this->unboxPropCtx !== ''
                        ? 'Cannot assign ' . $given . ' to property ' . $this->unboxPropCtx . ' of type int'
                        : ($this->unboxArgCtx !== '' ? $this->unboxArgCtx : 'Argument ') . 'must be of type int, ' . $given . ' given';
                }
                $r = $this->ssa->allocReg();
                $this->lastValue = $r;
                $this->lastValueType = 'i64';
                return '  ' . $r . ' = call i64 ' . $co . '(i64 ' . $keep . ', ptr ' . $this->coerceMsgTable($msgs) . ")\n";
            }
            // A by-ref scratch holds a callee's OUTPUT: a null there is no argument.
            if (!$this->intGuardOff) {
                $bad = $this->ssa->allocReg();
                $out = '  ' . $bad . ' = call i32 @__manticore_cell_int_bad(i64 ' . $keep . ")\n";
                $arms = [];
                foreach ([[1, 'null'], [2, 'array'], [3, 'string']] as $bw) {
                    $cnd = $this->ssa->allocReg();
                    $out .= '  ' . $cnd . ' = icmp eq i32 ' . $bad . ', ' . (string)$bw[0] . "\n";
                    $arms[] = [$cnd, $this->unboxPropCtx !== ''
                        ? 'Cannot assign ' . $bw[1] . ' to property ' . $this->unboxPropCtx . ' of type int'
                        : ($this->unboxArgCtx !== ''
                            ? $this->unboxArgCtx . 'must be of type int, ' . $bw[1] . ' given'
                            : 'Argument must be of type int, ' . $bw[1] . ' given')];
                }
                $out .= $this->emitColdRaise($arms, 'TypeError');
            }
            $this->lastValue = $keep;
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_cell_to_int_arg(i64 ' . $keep . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($pk === Type::KIND_FLOAT) {
            // A boxed cell is a NaN-pattern i64; reinterpreting it as a double
            // yields NaN. Unbox by tag to a real double (the caller coerces it
            // back through the i64 carrier for the ABI).
            $this->rt->needsTaggedToFloat = true;
            $r = $this->ssa->allocReg();
            $out = '  ' . $r . ' = call double @__manticore_tagged_to_double(i64 ' . $this->lastValue . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'double';
            return $out;
        }
        if ($pk === Type::KIND_OBJ && $pt->class !== null && isset($this->enums[$pt->class])) {
            // Enum cell → the ORDINAL a typed-enum consumer expects. The cell is
            // box_object(singleton); mask to the data ptr, load ordinal @+16
            // (mirrors emitEnumCellSingletons' layout), NOT the raw payload.
            $m = $this->ssa->allocReg();
            $out = '  ' . $m . ' = and i64 ' . $this->lastValue . ", 281474976710655\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $m . " to ptr\n";
            $g = $this->ssa->allocReg();
            $out .= '  ' . $g . ' = getelementptr i8, ptr ' . $p . ", i64 " . (string)\Compile\MemoryAbi::ENUM_ORDINAL_OFFSET . "\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = load i64, ptr ' . $g . "\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($pk === Type::KIND_STRING) {
            // A cell reaching a STRING consumer need not HOLD a string: the keys
            // of a mixed-key array come back from array_keys as cells, and an
            // int key handed to `strcasecmp(string,string)` (array_diff_uassoc's
            // comparator) arrived as the bare payload — 0 for key 0, i.e. a NULL
            // pointer the callee dereferenced. Render the scalar tags; keep the
            // plain strip for everything pointer-shaped, so a null `?string` stays
            // NULL and an object/array cell is untouched.
            $this->rt->needsCellToStrPtr = true;
            $this->rt->needsTaggedToStr = true;
            // An i64 like the plain strip handed back: this helper serves every cell→string
            // boundary, and a `return` site stores the result straight into an i64 slot.
            $ri = $this->ssa->allocReg();
            $out = '  ' . $ri . ' = call i64 @__manticore_cell_to_strw(i64 ' . $this->lastValue . ")\n";
            if ($this->collectCellStrOwn) {
                // A rendered scalar is a fresh string the CALLER must free after
                // the call; a stripped pointer is the cell's own (0 = borrowed).
                $ow = $this->ssa->allocReg();
                $out .= '  ' . $ow . ' = call i64 @__manticore_cell_str_own(i64 ' . $this->lastValue . ', i64 ' . $ri . ")\n";
                $this->cellStrOwn = $ow;
            }
            $this->lastValue = $ri;
            $this->lastValueType = 'i64';
            return $out;
        }
        // A CLOSURE is boxed like an object ({@see boxToCell}): left out, a
        // `\Closure` return or argument read out of a cell element handed the
        // tagged word on as the closure pointer.
        // An object UNION is the bare object pointer `obj<C>` is ({@see boxToCell}
        // boxes both by box_object): left out, a cell stored into a `vec[A|C]`
        // slot kept its tag bits under an `obj` hint.
        if ($pk === Type::KIND_CLOSURE && ($pt->class ?? '') === '') {
            // A `callable` slot may hold a function-NAME string (`'C::m'` out of an
            // erased element): it stays tagged, the one shape the invoke can tell
            // from a closure env ({@see EmitLlvmCalls::emitErasedInvokeArms}); a raw
            // string pointer there was jumped to as a closure.
            $w = $this->lastValue;
            $top = $this->ssa->allocReg();
            $out = '  ' . $top . ' = lshr i64 ' . $w . ", 48\n";
            $isStr = $this->ssa->allocReg();
            $out .= '  ' . $isStr . ' = icmp eq i64 ' . $top . ", 65524\n";
            $m = $this->ssa->allocReg();
            $out .= '  ' . $m . ' = and i64 ' . $w . ", 281474976710655\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = select i1 ' . $isStr . ', i64 ' . $w . ', i64 ' . $m . "\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($pk === Type::KIND_ARRAY || $pk === Type::KIND_OBJ || $pk === Type::KIND_CLOSURE || $pk === Type::KIND_UNION) {
            $r = $this->ssa->allocReg();
            $out = '  ' . $r . ' = and i64 ' . $this->lastValue . ", 281474976710655\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out . $this->conformToClaim($pt, $r);
        }
        return '';
    }

    /**
     * An array leaving a CELL channel for a CONCRETE element claim: the cell
     * may hold a buffer a cell writer rebuilt as cells (a `: array<K,V>|null`
     * return boxes its typed array that way), and the typed consumer reads raw
     * words — a boxed 5 read as -4222124650659835. The static claim is
     * re-established where the buffer comes back, exactly as after a by-ref
     * erased callee ({@see \Compile\Runtime\UnifiedArrayRuntime::emitArrayConform}):
     * a CELL-hinted buffer is unboxed in place to the claimed kind, any other
     * hint is left alone.
     */
    private function conformToClaim(Type $pt, string $word): string
    {
        if ((!$pt->isVec() && !$pt->isAssoc()) || $pt->isShape()) { return ''; }
        $el = $pt->element;
        if ($el === null) { return ''; }
        $code = $this->elementHintCodeForType($el);
        if ($code === null || $code === \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) { return ''; }
        $p = $this->ssa->allocReg();
        return '  ' . $p . ' = inttoptr i64 ' . $word . " to ptr\n"
            . '  call void @__mir_array_conform(ptr ' . $p . ', i64 ' . (string)$code . ")\n";
    }

    /**
     * Transform the current lastValue into an i64 that is 0/non-0 for its PHP
     * truthiness. A CELL unboxes by tag; a STRING is falsy for "" and "0" (a raw
     * ptr coerce would read any non-null string, incl. "", as truthy) — box it
     * (box_ptr is bit-ops, no alloc) and reuse the tagged-truthy byte check; any
     * other type coerces to i64 unchanged (the caller's `icmp ne 0` is correct).
     * Split from emitCondVal so the short-ternary (`?:`) can compute truthiness
     * WITHOUT clobbering the raw operand it reuses as its then-value.
     */
    /** A float's truthiness as i64 0/1: -0.0 is falsy in php and its bits are
     *  not 0. The value is a double or its bits in an i64 carrier. */
    private function floatTruthy(): string
    {
        $out = '';
        $v = $this->lastValue;
        if ($this->lastValueType !== 'double') {
            $out .= $this->coerceToI64();
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = bitcast i64 ' . $this->lastValue . " to double\n";
            $v = $d;
        }
        $bit = $this->ssa->allocReg();
        $out .= '  ' . $bit . ' = fcmp une double ' . $v . ", 0.0\n";
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = zext i1 ' . $bit . " to i64\n";
        $this->lastValue = $r;
        $this->lastValueType = 'i64';
        return $out;
    }

    private function truthinessOf(Type $t, ?Node $n = null): string
    {
        // A bare `array` param erased to KIND_UNKNOWN would fall through to the
        // raw `icmp ne 0` below — and `[]` lowers to the non-null empty-array
        // singleton, so EVERY empty array read as TRUE. `if (!$aliases) return;`
        // in symfony's AsCommand ctor therefore did not return, and the body it
        // guards rewrote $this->name from an erased array. The declared hint is
        // the only surviving evidence that the slot holds an array pointer.
        if ($t->kind === Type::KIND_UNKNOWN && $n !== null
            && $n->kind === Node::KIND_LOAD_LOCAL
            && isset($this->arrayHintedParams[$n->name])) {
            return $this->truthinessOf(Type::vec(Type::unknown()));
        }
        // The same erasure through a REFERENCE (`array &$x`): `empty($x)` and
        // `if (!$x)` read the non-null `[]` singleton as TRUE. The referenced
        // slot may hold the raw pointer or a tagged cell, so box only an untagged
        // word before the tagged length check.
        if ($t->kind === Type::KIND_UNKNOWN && $n !== null
            && $n->kind === Node::KIND_LOAD_LOCAL
            && isset($this->arrayHintedRefParams[$n->name])) {
            $out = $this->coerceToI64();
            $raw = $this->lastValue;
            $this->rt->needsTagged = true;
            $this->rt->needsTaggedTruthy = true;
            $tagged = $this->ssa->allocReg();
            $out .= '  ' . $tagged . ' = icmp ugt i64 ' . $raw . ', ' . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n";
            $p = $this->ssa->allocReg();
            $out .= '  ' . $p . ' = inttoptr i64 ' . $raw . " to ptr\n";
            $ba = $this->ssa->allocReg();
            $out .= '  ' . $ba . ' = call i64 @__manticore_box_array(ptr ' . $p . ")\n";
            $pick = $this->ssa->allocReg();
            $out .= '  ' . $pick . ' = select i1 ' . $tagged . ', i64 ' . $raw . ', i64 ' . $ba . "\n";
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_tagged_truthy(i64 ' . $pick . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($t->kind === Type::KIND_CELL) {
            $this->rt->needsTaggedTruthy = true;
            $out = $this->coerceToI64();
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_tagged_truthy(i64 ' . $this->lastValue . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($t->kind === Type::KIND_STRING) {
            $out = $this->boxToCell(Type::string_());
            $this->rt->needsTaggedTruthy = true;
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_tagged_truthy(i64 ' . $this->lastValue . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($t->kind === Type::KIND_FLOAT) { return $this->floatTruthy(); }
        // An array is falsy iff empty (len 0); a raw ptr coerce reads any
        // non-null array (incl. `[]`) as truthy. Tag the raw ptr (box_array is
        // bit-ops + a null guard, no element rebuild) and reuse tagged-truthy's
        // length check.
        if ($t->isArray()) {
            $out = $this->coerceToPtr();
            $this->rt->needsTagged = true;
            $ba = $this->ssa->allocReg();
            $out .= '  ' . $ba . ' = call i64 @__manticore_box_array(ptr ' . $this->lastValue . ")\n";
            $this->rt->needsTaggedTruthy = true;
            $r = $this->ssa->allocReg();
            $out .= '  ' . $r . ' = call i64 @__manticore_tagged_truthy(i64 ' . $ba . ")\n";
            $this->lastValue = $r;
            $this->lastValueType = 'i64';
            return $out;
        }
        return $this->coerceToI64();
    }

    private function coerceToI64(): string
    {
        if ($this->lastValueType === 'i64') { return ''; }
        if ($this->lastValueType === 'double') {
            $reg = $this->ssa->allocReg();
            $out = '  ' . $reg . ' = bitcast double ' . $this->lastValue . " to i64\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return $out;
        }
        if ($this->lastValueType === 'ptr') {
            $reg = $this->ssa->allocReg();
            $out = '  ' . $reg . ' = ptrtoint ptr ' . $this->lastValue . " to i64\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'i64';
            return $out;
        }
        return '';
    }

    private function llvmStringBytes(string $s): string
    {
        if (\is_null($s) || $s === '') { return ''; }
        $out = '';
        $n = \strlen($s);
        for ($i = 0; $i < $n; $i = $i + 1) {
            // the runtime substr is C-strlen bounded, so `substr($s,$i,1)` on a
            // string with an embedded NUL truncates → bytes after the NUL emit
            // as \00 (the trim mask `\0\x0B`, any `\xNN`/binary literal).
            $code = \ord($s[$i]);
            if ($code === 92 || $code === 34 || $code < 0x20 || $code >= 0x7F) {
                $out .= '\\' . $this->hexByte($code);
                continue;
            }
            $out .= $s[$i];
        }
        return $out;
    }

    /**
     * Materialize `$this->lastValue` as a `ptr` — used when an
     * inttoptr is needed (e.g. a vec ptr came in as the i64 slot
     * payload).
     */
    private function coerceToPtr(): string
    {
        if ($this->lastValueType === 'ptr') { return ''; }
        $out = '';
        // A DOUBLE carrier used where a pointer is wanted used to fall through
        // this function untouched, so the double landed in the IR as the pointer
        // operand — `icmp eq ptr 0.0, null`, which does not even verify. It
        // reaches here from a dynamic-name dispatch arm, where every
        // arity-compatible candidate is emitted against the same argument values
        // and one of them declares a string/array where the value is a float.
        // The arm is unreachable at runtime; it still has to be well-formed.
        // Route it through the i64 carrier, exactly like the raw-bits reading
        // every other float-crossing-an-i64-boundary does.
        if ($this->lastValueType === 'double') {
            $bits = $this->ssa->allocReg();
            $out .= '  ' . $bits . ' = bitcast double ' . $this->lastValue . " to i64\n";
            $this->lastValue = $bits;
            $this->lastValueType = 'i64';
        }
        if ($this->lastValueType === 'i64') {
            $reg = $this->ssa->allocReg();
            $out .= '  ' . $reg . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
            $this->lastValue = $reg;
            $this->lastValueType = 'ptr';
            return $out;
        }
        return $out;
    }

    /**
     * Render a PHP float as an LLVM IR literal. LLVM accepts both
     * decimal (`1.5`, `1.500000e+00`) and bit-exact hex
     * (`0x3FF8000000000000`) forms; decimal is human-readable and
     * round-trips for the small set of literals current MIR
     * surfaces. Forces a decimal point so LLVM doesn't parse an
     * integer-looking value as `i64`.
     */
    private function formatFloat(float $v): string
    {
        // INF / NAN have no decimal form LLVM accepts — emit the exact IEEE-754
        // double bit pattern in hex (LLVM `double 0x...`). Detected with plain
        // fcmp (NaN != itself; |v| past the finite max is infinite) so this
        // works in the self-hosted compiler too (no is_nan/is_infinite builtin).
        if (!($v == $v)) { return '0x7FF8000000000000'; }
        // ±INF detection must NOT compare against a DBL_MAX *literal*: that
        // literal, parsed by the runtime's own strtod, can itself round to
        // INF, making `INF > DBL_MAX_literal` == `INF > INF` == false — then
        // +INF leaks through to `(string)$v` = "inf" and we emit the INVALID
        // IR token `inf.0`. A finite value satisfies `v - v == 0`; ±INF gives
        // `INF - INF == NaN != 0`. Threshold-free, so it always fires.
        $d = $v - $v;
        if (!($d == 0.0)) {
            return ($v > 0.0) ? '0x7FF0000000000000' : '0xFFF0000000000000';
        }
        // `(string)$v` uses PHP `precision` (14 sig figs) → a literal like
        // 0.30000000000000004 would round to "0.3" and the emitted constant
        // (and any `=== 0.300…04`) would be WRONG. 17 significant digits is the
        // round-trip width for binary64, so `%.17g` reproduces the exact double
        // (LLVM parses the decimal to the nearest double = the original bits).
        $s = \sprintf('%.17g', $v);
        // Belt-and-suspenders: if the float→string ever yields a non-numeric
        // word ("inf"/"nan"/"INF"), never let it reach the IR — map to the
        // IEEE-754 bit pattern by sign (NaN already handled above).
        if ($s === 'inf' || $s === 'INF' || $s === 'nan' || $s === 'NAN') {
            return ($v < 0.0) ? '0xFFF0000000000000' : '0x7FF0000000000000';
        }
        // LLVM requires a decimal point in the MANTISSA. Bare "5" is parsed as
        // i64 (rejecting the surrounding `bitcast double`); an exponent form
        // with no point — "1e+308" (manticore's float→string) — is likewise
        // rejected. So locate the exponent and the dot manually (self-host
        // strpos returns -1 on miss, so scan), and inject ".0" before the
        // exponent (or at the end) when the mantissa has no point.
        $n = \strlen($s);
        $ePos = -1;
        $dotPos = -1;
        for ($i = 0; $i < $n; $i = $i + 1) {
            $c = \substr($s, $i, 1);
            if ($c === '.') { $dotPos = $i; }
            if ($c === 'e' || $c === 'E') { $ePos = $i; break; }
        }
        if ($dotPos >= 0) { return $s; }            // already has a point
        if ($ePos < 0) { return $s . '.0'; }        // "5" -> "5.0"
        return \substr($s, 0, $ePos) . '.0' . \substr($s, $ePos); // "1e+308" -> "1.0e+308"
    }
}
