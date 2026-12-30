<?php

namespace Compile;

/**
 * Single source of truth for object / assoc memory layout, refcount
 * encoding, and cycle-collector state bits. Every direct GEP offset
 * in the codegen flows through one of these constants.
 *
 * Versioning: bump {@see MemoryAbi::VERSION} whenever any layout
 * here changes. Nothing surfaces it yet (docs/design/memory-abi.md §9),
 * and a bump needs no cold seed: the previous generation's `bin/build`
 * carries it (AGENTS.md, bootstrap corollaries).
 *
 * Design notes: `docs/design/memory-abi.md`.
 */
final class MemoryAbi
{
    /**
     * Bump on any layout / encoding change.
     *
     * v16: both v15 lineages at once — the int bucket hash is
     * (k ^ k>>12) * golden and a bucket word is `(h32 << 32) | (entry_index + 1)`
     * (h32 = low 32 bits of the key hash), not a bare `entry_index + 1`; the
     * bucket index is trusted, not validated, so a library built with the old
     * hash or word would miss keys in the arrays it built. AND the exception
     * object is the zero-cost `_Unwind_Exception` header + Throwable pointer
     * (`EXC_*`, docs/design/memory-abi.md §7b). Either v15 alone is a
     * different layout, so neither may link with a v16 object.
     *
     * v17: a Generator frame OWNS every cell of its header — current@16,
     * key@24, sent@40 and retval@48 (now a tagged cell, was a raw word) — and
     * `__mir_str_reclaim` destroys a frame it frees (`__mir_gen_destroy`):
     * state ≥ 0 re-enters the resume function at `-2 - state`. A v16 resume
     * function has no such entry and its readers take retval raw.
     *
     * v18: v17 above AND the native-buffer lineage — the `BUF_*` block layout
     * (`__mir_nbuf_*`, a SplFixedArray / `Manticore\Ds` element store) and the
     * class descriptor's `json_fn@56` slot, and buffer kind 12 (`U64`). That lineage also called itself v17
     * on its own branch, so the two v17s are different layouts and neither may
     * link with a v18 object.
     *
     * v19: the class descriptor grows `visit_fn@64` ({@see
     * DESCRIPTOR_VISIT_FN_OFFSET}); a v18 descriptor is 8 bytes short and the
     * json encoder would read past it.
     *
     * v20: Manticore\Ds hash table block (`HMAP_*`, `__mir_hmap_*`); the
     * cell object-tag constants (`CELL_TAG_OBJ` / `CELL_TAG_SHIFT` /
     * `CELL_TAG_MASK`, `CELL_OBJ_MIN_PAYLOAD`) the cycle-collector walkers read;
     * and the linkonce `__mir_array_set_str` / `isset_str` / `pos_str` /
     * `ref_slot_str` canonicalise a numeric-string key to its int key at run
     * time (#86) — a v19 body of the same name stores "11" as a string key,
     * so a v19 object must not coalesce with them.
     * The hash index also uses `HMAP_SLOT_DEAD` (u32 0xFFFFFFFE): a delete
     * leaves a dead slot instead of back-shifting; lookups skip it, an insert
     * reuses it after a miss.
     *
     * v21: a capturing closure's DROP fn (`env-16`) takes a mode — `drop(env, 4)`
     * releases the captures, 0..3 / -1 are the cycle collector's walk of a
     * Closure-typed property. A v20 fn takes no mode and would release the
     * captured objects of a node the collector is reclaiming.
     *
     * v22: a PACKED heap array's `buckets@48` word is its HEAD GAP ({@see
     * ARRAY_HEAD_GAP_OFFSET}): `array_shift` slides the header forward one slot
     * instead of moving the data, so the malloc block starts `gap*8` bytes before
     * the tag. A v21 release / promote / realloc frees `ptr-8` — the middle of
     * a v22 block.
     *
     * v23: a DENORMAL float whose bits fall in (0xFFFF, 2^48) is boxed with
     * {@see FLOAT_DENORM_TAG} or'ed in (a signaling-NaN word, never produced
     * otherwise — box_float canonicalizes every NaN), so a cell can never look
     * like a heap pointer. Every cell -> double read decodes it.
     *
     * v24: an object whose class tree declares a typed property php starts
     * UNINITIALIZED carries an INIT BITMAP ({@see INIT_MAP_SLOT_BYTES}) at an
     * offset agreed across the tree, past every member's properties and bag;
     * the instance grows by its words. A v23 object of such a class is shorter.
     *
     * v26: exceptions are error-return: a throw stores the Throwable in the
     * slot `@__mc_exc` and every call that may throw tests it (no unwinding,
     * no `EXC_*` exception object). A v25 object raises through the unwinder,
     * which a v26 caller never consults.
     *
     * v27: a closure env's magic word carries the cycle collector's bits
     * ({@see CLOSURE_REFCAP_BIT}, {@see CLOSURE_SLOT_MASK}) and its DROP fn takes
     * modes 5 / 6. A v26 object compares the magic without those bits masked and
     * reads a mode 5 as a release.
     *
     * v28: a string hash is 62 bits; the top two bits of the hash word say what is known about the bytes
     * ({@see STRING_UTF8_VALID}, {@see STRING_UTF8_ASCII}). A v27 object bakes and compares 64-bit hashes.
     */
    public const VERSION = 28;

    /** Class ids ({@see \Compile\Mir\ClassDef::stableId}) are below this; from here up: closures, the exit and generator-kill markers. */
    public const CLASS_ID_LIMIT = 1000000000000037;

    // ─── rc self-routing tag (obj/vec only) ───────────────────────

    /**
     * obj/vec allocations carry an 8-byte tag at `ptr-8` holding
     * {@see RC_TAG_MAGIC}; the data ptr is `malloc_base + 8`. The rc
     * helpers read `ptr-8`: the magic ⇒ obj/vec (rc at `ptr+8`),
     * anything else ⇒ the ptr is a string (whose own rc lives at
     * `ptr-8`, always a small count or -1, never the magic). This lets
     * `__mir_rc_retain` / `_release` SELF-ROUTE regardless of the
     * static type the call site guessed — killing the string↔obj/vec
     * misroute (the enum/arena heisenbug). Strings/assoc are untouched.
     */
    public const RC_TAG_OFFSET = -8;

    /**
     * Sentinel at obj/vec `ptr-8`. Chosen far above any real refcount
     * (`< 2^56`, {@see RC_MASK}) and distinct from the immortal -1, so a
     * string's rc word can never collide with it.
     */
    public const RC_TAG_MAGIC = 0x7E66000000000000;

    /**
     * Distinct sentinel at assoc `ptr-8`. Assoc allocations are tagged
     * via `__mir_alloc_assoc_tagged` (data ptr = `malloc_base + 8`), so
     * this word is always the assoc's own reserved tag — reading
     * `ptr-8` is never out-of-bounds. One greater than
     * {@see RC_TAG_MAGIC} so the two container kinds are positively
     * distinguishable: a vec/obj wrongly routed into an assoc rc helper
     * carries {@see RC_TAG_MAGIC} here (NOT this), so the helper bails
     * before an OOB rc access (the empty-`[]`→vec misroute, the latent
     * `assoc_retain`-on-a-vec UAF).
     */
    public const ASSOC_TAG_MAGIC = 0x7E66000000000001;

    /**
     * Sentinel at an enum-case singleton's `data-8`. A case mimics the object
     * layout (descriptor at +0, ordinal at +16) but is a `constant` — immortal,
     * never rc-touched. It used to carry a plain 0 here, which the rc helpers
     * correctly skipped but which is indistinguishable from arbitrary memory: a
     * RAW erased carrier holding an enum case could not be told apart from a
     * bare pointer, so `instanceof` had to answer false for every case. A magic
     * of its own says "descriptor at +0, but do NOT rc me".
     */
    public const ENUM_TAG_MAGIC = 0x7E66000000000004;

    /**
     * The NaN-boxed NULL cell — header | tag(NULL=3), i.e. what
     * `@__manticore_box_null` returns. A cell carries its type in the tag, so a
     * cell-typed value that is null is NOT i64 0: `$x === null` on a
     * `mixed` compiles to a tag==3 test ({@see EmitLlvmExpr::emitCmp}).
     *
     * ⚠ This is why it must also be the LINK-TIME initialiser of a cell-typed
     * module global (`public static mixed $cb = null;`, or one with no default
     * at all). Leaving such a cell at raw 0 makes it read back as int 0, so
     * `=== null` answers FALSE for a property nobody ever assigned — and code
     * that guards an optional callback that way then calls through a null
     * pointer. {@see LowerClasses} registers this constant for those cells.
     */
    public const CELL_NULL = -3659174697238528;

    /**
     * The MISS word of `__mir_array_lookup_{int,str,cell}`: those return the
     * ADDRESS of an element's value word, and on a miss the address of this
     * global, which holds {@see CELL_NULL}. A caller loads the word and tests it
     * against CELL_NULL — one test for "absent" and "present but NULL" (both are
     * unset to `isset` and `??`). The address, not a value, is the sentinel
     * because a raw int element can hold any i64. Never store through it.
     */
    public const ARRAY_LOOKUP_MISS_SYMBOL = '__mir_array_miss_word';

    /** `0xFFF8000000000000`: OR'd onto a raw object pointer, the OBJECT cell
     *  that carries it — what an `object`-hinted PHP parameter expects when
     *  emitted IR calls a PHP helper with a receiver it holds raw. */
    public const CELL_OBJ = -2251799813685248;

    /** `0xFFF0000000000000`: an i64 word unsigned-GREATER than this carries a
     *  cell tag; anything at or below it is a raw double (or, in a raw slot, a
     *  pointer — every userspace address fits the 48 payload bits). */
    public const CELL_TAGGED_MIN = -4503599627370496;
    /** Native backend only: the "not passed" mark of a dynamic call's argument (a NULL-tagged word with payload 1,
     *  never a value: the thunk replaces it by the parameter's default or raises). */
    public const CELL_UNDEF_ARG = -3659174697238527;

    /**
     * Sentinel at a `#[Struct]` instance's `ptr-8`. A struct is a value type
     * with NO header at all — no descriptor at +0, no rc at +8 — yet it is
     * allocated through the same `__mir_alloc_tagged`, so it used to carry
     * {@see RC_TAG_MAGIC} and advertise a header it does not have. Any consumer
     * that self-routes on the tag (`__mir_cell_drop`, the raw `instanceof`
     * carrier check) would then read a PROPERTY slot as a descriptor or an rc.
     */
    public const STRUCT_TAG_MAGIC = 0x7E66000000000005;

    /**
     * Sentinel in a GENERATOR FRAME's `cap@-24`. A frame borrows the string rc
     * header so the existing string helpers free it, which leaves it with no
     * identity of its own: `ptr-8` holds the rc COUNT, exactly like a string's,
     * so a carrier of unknown repr could not be told apart from one.
     *
     * That mattered once `foreach` learned to drive a generator behind an erased
     * carrier ({@see \Compile\Mir\Passes\EmitLlvmControl::genFrameProbeIr}) — the
     * "no object magic at ptr-8" test alone would have claimed every raw ARRAY
     * and every raw STRING as a frame. `cap` is unused by a frame (the creator
     * stored 0 there) and is a small byte count for a real string, so it can
     * carry this without disturbing either. Probe it only AFTER `ptr-8` has
     * ruled out the container magics: strings and frames both have the full
     * 32-byte header, so `-24` is in bounds for whatever is left.
     */
    public const GENERATOR_TAG_MAGIC = 0x7E66000000000006;

    /**
     * Sentinel in a CAPTURING CLOSURE ENV's `hash@-32`, the exact analogue of
     * {@see GENERATOR_TAG_MAGIC}. The env is `[fn_ptr, cap0, cap1, …]` and its
     * VALUE POINTER must keep pointing at `fn_ptr`: every capture offset, the
     * indirect dispatch through slot 0 and the capture-prefixed closure ABI all
     * index from there. So its lifetime header can only live at NEGATIVE
     * offsets, and it borrows the STRING header's shape (base = `ptr - 32`,
     * rc@-8) so even a misrouted generic release frees the right base.
     *
     * The two spare words carry what a string has no use for and a closure
     * cannot do without: the per-closure RETAIN and DROP functions, which
     * co-own / release exactly the captures this env holds; both are null when
     * the env owns nothing. Every closure literal carries the header, so the
     * magic is also what `instanceof Closure` tests at run time.
     *
     * `rc = -1` marks an immortal env, the same convention string literals use.
     */
    public const CLOSURE_TAG_MAGIC = 0x7E66000000000007;

    /**
     * Bits 8..23 of a closure env's magic word carry its SHAPE,
     * `(env slots << 1) | slot-1-is-$this`, so a rebind of a closure whose
     * literal the call site cannot name copies the right number of slots and
     * only replaces a real `$this`. The shape rides in the env because the
     * code pointer cannot key it: SplitModule gives every part its own copy of
     * an `internal` closure body. Every test of the magic masks these bits.
     */
    public const CLOSURE_SHAPE_SHIFT = 8;

    /** `~0xFFFFFFFFFF00`: the magic word with its shape and collector bits cleared. */
    public const CLOSURE_MAGIC_MASK = -281474976710401;

    /**
     * The class id a runtime `instanceof` gives a closure. An env's slot 0 is
     * its code pointer, not a descriptor to read an id from. Declared classes
     * have positive ids and -1 stands for an interface.
     */
    public const CLOSURE_CLASS_ID = -2;

    /**
     * Bit 24 of a closure env's magic word: the env captures a reference box
     * whose value the cycle collector can follow (`use (&$f)`). Only such an
     * env can close a cycle through a reference (`$f -> box -> env -> box`), so
     * only it joins the collector's closure root buffer, at birth.
     */
    public const CLOSURE_REFCAP_BIT = 0x1000000;

    /**
     * Bits 25..47 of the magic word: the env's slot in the closure root buffer
     * plus one (0 = not buffered), so its free leaves the buffer in O(1).
     */
    public const CLOSURE_SLOT_SHIFT = 25;
    public const CLOSURE_SLOT_MASK = 0xFFFFFE000000;
    /** The largest slot + 1 the field holds; an env past it is not buffered. */
    public const CLOSURE_SLOT_MAX = 0x7FFFFF;

    /**
     * Sentinel at a REFERENCE BOX's `data-8`. A PHP reference is two or more
     * slots sharing one storage; the storage is this box, and every holder keeps
     * a cell tagged {@see CELL_TAG_REF} whose payload is `data`.
     *
     * The box mimics the obj/vec shape — `[magic@-8, value@0, rc@+8]` — so the
     * rc helpers find the count where they already look. It does NOT carry
     * {@see RC_TAG_MAGIC}, because that would also claim `value@0` is a
     * `class_id`: the release path would hand the referenced VALUE to
     * drop_dispatch as a class descriptor. Its own magic buys the rc layout
     * without the object claim, at the cost of one arm in retain/release.
     *
     * Never reached as a bare pointer — a box is only ever addressed through a
     * REF-tagged cell, through the slot of a promoted local, which holds
     * `data` and is read by the existing by-ref deref, or through a closure
     * env's by-ref capture.
     *
     * Every holder owns one count: the frame that made the box, each env that
     * captured it, each REF cell stored in an array / property. The last
     * release drops the value and frees the box (`__mir_ref_unref` /
     * `__mir_ref_release`). The magic is also the guard: a REF cell or a by-ref
     * capture can carry an address that is NOT a box (a property slot, a
     * static, a caller's slot), and the rc helpers leave those alone.
     */
    public const REF_TAG_MAGIC = 0x7E66000000000008;

    /** The box's {@see REF_TAG_MAGIC} word, relative to the data ptr. */
    public const REF_MAGIC_OFFSET = -8;

    /** The box's value word, relative to the data ptr the cell payload holds. */
    public const REF_VALUE_OFFSET = 0;

    /** The box's refcount word, relative to the data ptr. */
    public const REF_RC_OFFSET = 8;

    /** Bytes one box allocates: magic, value, rc. `data = base + 8`. */
    public const REF_BOX_BYTES = 24;

    /**
     * Cell tag nibble (bits 48-51) for a reference. The others are INT=1,
     * BOOL=2, NULL=3, PTR=4, BIGINT=5, FLOAT=6 (synthetic — any word outside the
     * tagged range), ARRAY=7, OBJECT=8; see {@see \Compile\Mir\Passes\
     * EmitLlvmExpr::cellTagIr}. 9 is the first free one.
     */
    public const CELL_TAG_REF = 9;
    public const CELL_TAG_OBJ = 8;
    public const CELL_TAG_INT = 1;
    public const CELL_TAG_PTR = 4;
    /** A cell's tag nibble is `(word >> CELL_TAG_SHIFT) & CELL_TAG_MASK`. */
    public const CELL_TAG_SHIFT = 48;
    public const CELL_TAG_MASK = 15;
    /** An object payload at or below this is a boxed enum ordinal, not a heap object. */
    public const CELL_OBJ_MIN_PAYLOAD = 65535;

    /**
     * BIGINT (tag 5): an int past the signed-48 inline form lives in a heap box
     * `[rc@0 | value@8]`, and the cell's payload points at the VALUE, so every
     * reader is a plain load. The box is COUNTED like any payload a cell
     * carries (`__mir_cell_retain` / `__mir_cell_drop`): it used to be immortal,
     * which leaked one box per boxing — a pointer-sized int (an object id, a
     * PCRE handle, a nanosecond clock) through a `mixed` slot on every call.
     */
    public const CELL_TAG_BIGINT = 5;
    public const BIGINT_BOX_SIZE = 16;
    /** The box's count, relative to the payload pointer. */
    public const BIGINT_BOX_RC_OFFSET = -8;
    /** The payload pointer, relative to the malloc base. */
    public const BIGINT_BOX_VALUE_OFFSET = 8;

    /**
     * `0x7FF0 << 48`: the exponent-all-ones header of a boxed risky denormal. The
     * low 48 bits are the double's own bits; the encoded set is {@see
     * FLOAT_DENORM_MIN_BITS} < low48 (so +Inf and the canonical NaN never match).
     * A raw denormal in that range would pass the `plausiblePtrIr` window and
     * be dereferenced by every `ptr-8` probe (`is_resource`, `instanceof`, ...).
     */
    public const FLOAT_DENORM_TAG = 9218868437227405312;
    /** Denormal bits at or below this stay raw: the probe's `> 0xFFFF` bound rejects them. */
    public const FLOAT_DENORM_MIN_BITS = 65535;

    /** A cell's 48-bit payload field, `0xFFFFFFFFFFFF`. */
    public const CELL_PAYLOAD_MASK = 281474976710655;

    /** `(CELL_TAG_REF << 48) | 0xFFF0000000000000` — the header of a REF cell.
     *  Cross-check: the same formula at tag 3 gives {@see CELL_NULL}. */
    public const CELL_REF_TAG_BITS = -1970324836974592;

    /**
     * The argc bit of a native dynamic call (`<fn>$t(env, argc, argv)`, docs/design/native/closures.md) that binds
     * the result by reference (`$r = &$f()`): the thunk of a by-ref function whose box holds a cell answers a REF
     * cell over that box (+1 on the box) instead of the value; every other thunk masks the bit off with the spread
     * bit (1 << 40) and answers its value, which the call site boxes fresh.
     */
    public const THUNK_REF_ARGC = 1 << 41;

    /**
     * Native method-name table (docs/design/native/name-tables.md): `nrt_mtab` `{cid, class record}*` sorted by class id,
     * a class record `[n, {name hash, row}*n]` sorted by hash, a row of these word offsets (MASK: the receiver mask, 0 for a static method). Visibility 0 public,
     * 1 protected, 2 private; the related ids `[n, id*]` (sorted) of a protected row are its declaring class's ancestors
     * and descendants.
     */
    public const MTAB_ROW_NAME = 0;
    public const MTAB_ROW_THUNK = 8;
    public const MTAB_ROW_MASK = 16;
    public const MTAB_ROW_VIS = 24;
    public const MTAB_ROW_DECL = 32;
    public const MTAB_ROW_REL = 40;
    /** the declaring class's display name (an Error's text) */
    public const MTAB_ROW_DNAME = 48;
    public const MTAB_ROW_SIZE = 56;
    /**
     * A cell method-call helper's inline cache: {@see MTAB_IC_SLOTS} direct-mapped entries `(key, thunk, receiver mask, method
     * name)`. The key: the class id, plus the calling scope's class id + 1 shifted by {@see MTAB_IC_KEY_SHIFT}; its slot: the
     * two halves xor-ed, modulo the slots.
     */
    public const MTAB_IC_ENTRY = 32;
    public const MTAB_IC_ENTRY_SHIFT = 5;
    public const MTAB_IC_SLOTS = 8;
    public const MTAB_IC_THUNK = 8;
    public const MTAB_IC_MASK = 16;
    public const MTAB_IC_NAME = 24;
    public const MTAB_IC_KEY_SHIFT = 32;
    /**
     * The fewest live classes answering a method name for its cell calls to go through the method-name table; fewer keep the
     * class switch (a direct call per arm: no boxed arguments through a thunk). `NBE_MTAB_MIN` overrides it.
     */
    public const MTAB_MIN_CLASSES = 9;
    /** The scope word of a site that sees every member (prelude code, a bound closure). */
    public const MTAB_SCOPE_ANY = -1;

    /**
     * Native property-name table (docs/design/native/name-tables.md, stage 2): `nrt_ptab` `{cid, class record}*` sorted by
     * class id, a class record `[flags, n, {name hash, row}*n]` sorted by the display name's hash, a row of these word
     * offsets. The store words (CODE .. AUX) are the unserialize row's (unser-store-table.md); READ is the read code
     * (the same codes, 0 = code) with {@see PTAB_READ_INIT} when a read tests the init bit; VIS is 0 public, 1 protected,
     * 2 private, plus {@see PTAB_VIS_UNDECL} (a private slot declared above the class: hidden, the name is undeclared)
     * and {@see PTAB_VIS_RO} (readonly); REL the protected row's related ids `[n, id*]` (as MTAB_ROW_REL); SHADOW the row of
     * the same name an ancestor declares private (`ClassDef::shadowSlot`), 0 none.
     */
    public const PTAB_ROW_NAME = 0;
    public const PTAB_ROW_CODE = 8;
    public const PTAB_ROW_OFF = 16;
    public const PTAB_ROW_INIT = 24;
    public const PTAB_ROW_MASK = 32;
    public const PTAB_ROW_SFX = 40;
    public const PTAB_ROW_AUX = 48;
    public const PTAB_ROW_READ = 56;
    public const PTAB_ROW_VIS = 64;
    public const PTAB_ROW_DECL = 72;
    public const PTAB_ROW_REL = 80;
    public const PTAB_ROW_DNAME = 88;
    public const PTAB_ROW_SHADOW = 96;
    public const PTAB_ROW_SIZE = 104;
    public const PTAB_READ_INIT = 0x100;
    /** the slot of a lazy-ghost holder class (`ClassTable::$lazyHolders`): a clear init bit runs the initializer first */
    public const PTAB_READ_LAZY = 0x200;
    public const PTAB_VIS_UNDECL = 4;
    public const PTAB_VIS_RO = 8;
    /** Class record flags: a bag, a readonly class chain, and the magic methods it has. */
    public const PTAB_CLS_BAG = 2;
    public const PTAB_CLS_RO = 4;
    public const PTAB_CLS_GET = 8;
    public const PTAB_CLS_ISSET = 16;
    public const PTAB_CLS_SET = 32;
    public const PTAB_CLS_UNSET = 64;
    /** The fewest armable classes for a dynamic-name helper to read through the table; `NBE_PTAB_MIN` overrides it. */
    public const PTAB_MIN_CLASSES = 1;

    /** `(7 << 48) | 0xFFF0000000000000` — the header of an ARRAY cell, what a
     *  `mixed` slot holds when it holds an array. Same formula as the REF one. */
    public const CELL_ARRAY_TAG_BITS = -2533274790395904;

    /** Cell tag nibbles beside INT / PTR / BIGINT / OBJ / REF: BOOL payload 0/1,
     *  NULL the one word {@see CELL_NULL}, ARRAY an array header pointer. FLOAT
     *  is synthetic: a tag query answers it for any word at or below
     *  {@see CELL_TAGGED_MIN}; it is never stored. */
    public const CELL_TAG_BOOL = 2;
    public const CELL_TAG_NULL = 3;
    public const CELL_TAG_FLOAT = 6;
    public const CELL_TAG_ARRAY = 7;

    /** The header word of a cell tagged `$tag`: `CELL_TAGGED_MIN | ($tag << CELL_TAG_SHIFT)`.
     *  `cellHeader(CELL_TAG_NULL) === CELL_NULL`, `cellHeader(CELL_TAG_ARRAY) ===
     *  CELL_ARRAY_TAG_BITS`, `cellHeader(CELL_TAG_REF) === CELL_REF_TAG_BITS`. */
    public static function cellHeader(int $tag): int
    {
        return self::CELL_TAGGED_MIN | ($tag << self::CELL_TAG_SHIFT);
    }

    /** Per-closure retain fn, at `env - 24` (the string's unused `cap`). */
    public const CLOSURE_RETAIN_OFFSET = -24;

    /** Per-closure drop fn, at `env - 16` (the string's unused `len`). */
    public const CLOSURE_DROP_OFFSET = -16;

    // ─── String header (32 bytes) ─────────────────────────────────

    /**
     * Heap string layout: `[hash@-32, cap@-24, len@-16, rc@-8, bytes@0]`. The
     * data ptr is `malloc_base + 32`. Strings are BINARY-SAFE: `len` is the content
     * length and the single source of truth — `strlen()` / comparison read it,
     * NOT libc `strlen` (which stops at `\0`). A trailing NUL is kept only as a
     * convenience for libc interop (paths, printf `%s`). `rc@-8` and `bytes@0`
     * are unchanged so the rc/free string-vs-obj routing (it reads `ptr-8`)
     * stays valid; only the FREE base moves to `p-32`. `cap` is the byte
     * capacity of the data region (content + NUL); amortized `.=` appends in
     * place when `rc==1` and `len+addlen < cap`. Immortal strings (literals,
     * arena) carry rc=-1; literals carry a full header so `len` reads are valid.
     */
    public const STRING_HEADER_SIZE = 32;

    /**
     * Cached FNV-1a hash of the content, at `data_ptr - 32`. 0 = not yet
     * computed ({@see \Compile\Runtime\UnifiedArrayRuntime} hashStr fills it on
     * first hash of a HEADERED string and reuses it after — php's zend_string
     * hash cache, making repeated map lookups key-length-independent). String
     * literals bake the hash in at compile time (never hashed at runtime).
     *
     * The hash is the low 62 bits ({@see STRING_HASH_MASK}); the top two cache what a full scan of the content found.
     * Anything that changes the bytes in place stores 0 to the whole word. Read and written only through
     * {@see \Compile\Native\StrHdr} and {@see \Compile\Mir\StrHdr}.
     */
    public const STRING_HASH_OFFSET = -32;

    /** Hash word bits 0..61: the hash, 0 = not computed. */
    public const STRING_HASH_MASK = 0x3FFFFFFFFFFFFFFF;

    /** Hash word bit 63: the content is well-formed UTF-8. Clear = unknown, never "invalid". */
    public const STRING_UTF8_VALID = \PHP_INT_MIN;

    /** Hash word bit 62: every byte is < 0x80; never set without {@see STRING_UTF8_VALID} (a closure env's magic has it alone). */
    public const STRING_UTF8_ASCII = 0x4000000000000000;

    /** The two bits as the small int `Runtime\Unsafe\utf8_flags` answers: word >>> 62, so 2 = valid, 3 = valid and ASCII. */
    public const STRING_UTF8_SHIFT = 62;

    /** Byte capacity of the data region, at `data_ptr - 24`. */
    public const STRING_CAP_OFFSET = -24;

    /** Content length (binary-safe), at `data_ptr - 16`. */
    public const STRING_LEN_OFFSET = -16;

    /** Refcount word, at `data_ptr - 8` (small count, or -1 immortal). */
    public const STRING_RC_OFFSET = -8;

    /** The rc word of an immortal string (a literal, an arena string): retain / release skip it. */
    public const STRING_RC_IMMORTAL = -1;

    /** The rc word of a STATIC reference box (a module cell laid out as a box in writable data): immortal like
     *  {@see STRING_RC_IMMORTAL}, never 0 — rc 0 stays "being freed"; ref retain / release skip it. */
    public const REF_RC_STATIC = -1;

    /**
     * Header-relative (base = data_ptr - {@see STRING_HEADER_SIZE}) field
     * positions, derived so a single {@see STRING_HEADER_SIZE} change cascades.
     * The runtime writes the header off the malloc base; readers use the
     * negative data-relative offsets above.
     */
    public const STRING_HASH_AT  = self::STRING_HEADER_SIZE + self::STRING_HASH_OFFSET;
    public const STRING_CAP_AT   = self::STRING_HEADER_SIZE + self::STRING_CAP_OFFSET;
    public const STRING_LEN_AT   = self::STRING_HEADER_SIZE + self::STRING_LEN_OFFSET;
    public const STRING_RC_AT    = self::STRING_HEADER_SIZE + self::STRING_RC_OFFSET;

    /**
     * `ob_start()` nesting limit — the extent of the `@__mir_ob_stack` /
     * `@__mir_ob_inuse` arrays.
     *
     * ⚠ ABI, not a tuning knob. Those arrays are `linkonce_odr`, so the linker
     * keeps ONE definition across the user `.o` and the prebuilt stdlib `.o`;
     * if the two modules rendered different extents every accessor would index
     * whichever copy survived. The constant exists so no emitter can spell the
     * bound itself. Same lesson as the rc word's layout: a shared body's shape
     * is a fact about the link, not about the module emitting it.
     */
    public const OB_MAX_LEVELS = 64;

    /**
     * Small-string free-list size classes: two malloc bucket sizes that recycle
     * freed buffers (the pooled analogue of emalloc). A class's DATA capacity is
     * `alloc - STRING_HEADER_SIZE`; a freed buffer is recognised by that cap.
     */
    public const STRING_POOL0_ALLOC = 64;
    public const STRING_POOL1_ALLOC = 128;
    public const STRING_POOL0_CAP = self::STRING_POOL0_ALLOC - self::STRING_HEADER_SIZE;
    public const STRING_POOL1_CAP = self::STRING_POOL1_ALLOC - self::STRING_HEADER_SIZE;
    /** Maximum retained nodes per small-string free list. A self-host compiler
     * may release hundreds of millions of tiny IR fragments; an unbounded list
     * converts that legitimate churn into process-resident memory. */
    public const STRING_POOL_MAX = 8192;

    /**
     * Small-OBJECT pool (objects, vec/unified-array buffers, hash bucket
     * side-arrays). Strings keep their own two-class list above; everything
     * else used to go straight to libc, and malloc/free was ~24% of a loaded
     * server's leaf profile.
     *
     * The shape, and why it is this shape: one address range is reserved up
     * front and carved into SPAN-sized, SPAN-ALIGNED spans. A span's first word
     * holds its size-class index, so **free needs no size from its caller** —
     * mask the pointer down to its span and read the class. That is what keeps
     * the pool out of the ABI: no block header, no descriptor field, no offset
     * moves, nothing for a stale `.o` to disagree about.
     *
     * ⚠ A pooled block is mmap memory, NOT a malloc chunk: handing one to libc
     * `free()` aborts. Every free site for a pooled block kind must route
     * through `@__mir_pool_free`, which passes non-region pointers straight to
     * `free`. A missed site is loud (abort), never silent corruption.
     *
     * Classes are exact multiples of GRAIN — `idx = (n + GRAIN-1) / GRAIN`,
     * size = `idx * GRAIN` — so there are no rounding-waste tables and every
     * block is 16-byte aligned (doubles / object slots rely on it).
     */
    public const POOL_GRAIN = 16;
    public const POOL_MAX_SMALL = 512;
    /** Class indices 1..32; slot 0 exists so `idx` needs no bias. */
    public const POOL_CLASSES = self::POOL_MAX_SMALL / self::POOL_GRAIN + 1;
    public const POOL_SPAN_SIZE = 65536;
    /** Span word 0 = class index; the rest of the header keeps blocks aligned. */
    public const POOL_SPAN_HEADER = 64;
    /** Address space only — untouched pages are never committed. */
    public const POOL_REGION_BYTES = 1073741824;
    /** Written at block+8 while a block sits on a free list, under
     *  `MANTICORE_DEBUG_VERIFY` only: libc no longer sees the free, so this is
     *  what makes a double free loud again instead of a free-list cycle. */
    public const POOL_FREE_POISON = 0x7E66DEADF2EEF2EE;

    // ─── Object header (16 bytes) ─────────────────────────────────

    /** Non-`#[Struct]` instances reserve this much before properties. */
    public const OBJECT_HEADER_SIZE = 24;

    /**
     * v25: `i64` — the object HANDLE, php's `spl_object_id` / var_dump `#N`:
     * 1,2,3.. at `new`, reused LIFO after the object is freed. 0 = none (an
     * object freed, or one never numbered). Allocated by `@__mir_obj_handle_alloc`
     * after the header is written, released by `@__mir_obj_handle_free` at every
     * real free. A v24 object has no such word: its first property sits here.
     */
    public const OBJECT_HANDLE_OFFSET = 16;

    /**
     * Init bitmap (v24): bit `(slot_offset - OBJECT_HEADER_SIZE) / INIT_MAP_SLOT_BYTES`
     * of the i64 words at `ClassDef::$initMapOffset` is set once the slot has been
     * written. 0 at allocation (the instance template carries 0); `clone` copies
     * it; `unset()` clears it. Only word-wide slots of a property php starts
     * uninitialized are tracked. Bit `b` lives in word `b / INIT_MAP_WORD_BITS`.
     */
    public const INIT_MAP_SLOT_BYTES = 8;
    public const INIT_MAP_WORD_BITS = 64;

    /**
     * `ptr` — the class DESCRIPTOR (`@__mir_cd_<id> = { i64 class_id,
     * ptr drop_fn, ptr rmeta }`), NOT the raw id. instanceof / method dispatch /
     * exception catch read `class_id` at descriptor offset 0; object
     * release calls `drop_fn` (descriptor offset 8) INDIRECTLY. The
     * descriptor is `linkonce_odr`, so each class has one across every
     * separately-linked object — drops/dispatch compose without a central
     * id-switch that could lose a case (the residual cross-object drop leak).
     *
     * That same property is what makes it the reflection metadata hook: one
     * descriptor per class, keyed by a globally stable id, reachable from any
     * object in a single load. New fields APPEND — offsets 0/8 are ABI.
     * The struct is spelled in exactly one place:
     * {@see \Compile\Mir\RuntimeLibrary::descriptorType}.
     */
    public const OBJECT_DESCRIPTOR_OFFSET = 0;

    /** `i64` — class id, read at descriptor offset 0. Never 0. */
    public const DESCRIPTOR_CLASS_ID_OFFSET = 0;

    /** `ptr` — class drop function (or null), at descriptor offset 8. */
    public const DESCRIPTOR_DROP_FN_OFFSET = 8;

    /**
     * `ptr` — reflection metadata (`@__mc_rmeta_<id>`), or null when no
     * reflection reaches the class. The opt-in gate is what keeps this null:
     * a binary that never reflects pays 8 rodata bytes per class and nothing
     * else, because the metadata itself is never emitted and the linker never
     * sees a reference to keep its methods alive.
     */
    public const DESCRIPTOR_RMETA_OFFSET = 16;

    /** `ptr` — compiler-owned lightweight dynamic-method table, or null. */
    public const DESCRIPTOR_DYN_METHODS_OFFSET = 24;

    /**
     * One row of that table: `{ ptr name, ptr tramp, ptr declaring-class name,
     * i64 visibility }`. The last two decide whether a dynamic `$o->$m()` may
     * reach the method from its call site's scope ({@see DYN_METHOD_VIS_PUBLIC}).
     * v12: the row was `{ name, tramp }` and every private method was callable.
     */
    public const DYN_METHOD_ROW_SIZE = 32;
    public const DYN_METHOD_ROW_NAME_OFFSET = 0;
    public const DYN_METHOD_ROW_TRAMP_OFFSET = 8;
    public const DYN_METHOD_ROW_DECL_OFFSET = 16;
    public const DYN_METHOD_ROW_VIS_OFFSET = 24;
    public const DYN_METHOD_VIS_PUBLIC = 0;
    public const DYN_METHOD_VIS_PROTECTED = 1;
    public const DYN_METHOD_VIS_PRIVATE = 2;

    /**
     * The MAGIC-ONLY table: may an erased `$v->m()` only be answered by `__call`?
     * One row per class that has `__call` (inherited included), sorted by class id:
     * `{ i64 class_id, i64 nnames, ptr names }`. `names` is `[nnames x { i64 hash,
     * ptr lname }]`, every method the class has (php's `method_exists` set) lower-cased,
     * sorted by (hash, lname); `hash` is FNV-1a of the lower-cased name, computed at
     * compile time on both sides. A class absent from the table has no `__call`.
     * Module-local data read by the one generic `@__mc_magic_only_find`.
     */
    public const MAGIC_ONLY_ROW_SIZE = 24;
    public const MAGIC_ONLY_ROW_CID_OFFSET = 0;
    public const MAGIC_ONLY_ROW_NNAMES_OFFSET = 8;
    public const MAGIC_ONLY_ROW_NAMES_OFFSET = 16;
    public const MAGIC_ONLY_NAME_SIZE = 16;
    public const MAGIC_ONLY_NAME_HASH_OFFSET = 0;
    public const MAGIC_ONLY_NAME_PTR_OFFSET = 8;

    /**
     * A VERDICT inline cache, one mutable global per call site: `{ i64 w0, i64 w1, ptr lname,
     * i64 lhash }`. `w0`/`w1` are the cache (newest first, zero = empty), each the class
     * descriptor pointer the verdict was computed for OR'd with the verdict in bit 0
     * (descriptors are 8-byte aligned) — one aligned word, so a reader never sees a descriptor
     * paired with another class's verdict. `lname`/`lhash` are the site's constant key (the
     * lower-cased method name and its FNV-1a hash), read only on a miss.
     */
    public const IC_VERDICT_BIT = 1;
    public const VERDICT_IC_NAME_OFFSET = 16;
    public const VERDICT_IC_HASH_OFFSET = 24;

    /**
     * `ptr` — `@__mir_props_<id>`, or null for a class with neither declared
     * properties nor a bag. Returns the object's properties as a FRESH assoc
     * (declared first, then the bag); how `json_encode` / `(array)` /
     * `get_object_vars` inside `manticore_stdlib.o` reach an application class.
     */
    public const DESCRIPTOR_PROPS_FN_OFFSET = 32;

    /**
     * `ptr` — `@__mir_cmpview_<id>`, or null for a class with nothing to
     * compare (no properties, no bag). Returns the object's COMPARE VIEW as a
     * FRESH `assoc[string, cell]`: EVERY declared property (private and
     * protected too — php compares the whole property table, which is not what
     * the public {@see DESCRIPTOR_PROPS_FN_OFFSET} view shows) in declaration
     * order, then the bag; or, for a class that marks properties
     * `#[\Manticore\Attr\CompareKey]`, exactly those. What the generic
     * `__mir_obj_compare` hands to the array compare for `==` / `<=>`.
     */
    public const DESCRIPTOR_CMP_VIEW_FN_OFFSET = 40;

    /**
     * `i64` — the COMPARE GROUP: two objects are compared through their views
     * only when their groups are equal, else they never equal and order as
     * uncomparable (php's rule for objects of different classes). A plain
     * class's group is its own class id; every class with a
     * {@see CMP_GROUP_KEYED} view shares one group, which is how php's custom
     * handlers that compare ACROSS classes (a DateTime against a
     * DateTimeImmutable, by instant) are expressed.
     */
    public const DESCRIPTOR_CMP_GROUP_OFFSET = 48;

    /**
     * `ptr` — `i64 (i64 cell)`: the object's `jsonSerialize()` result as an
     * owned cell, or null for a class that is not JsonSerializable. A pure
     * function of the class, like {@see DESCRIPTOR_PROPS_FN_OFFSET}: how the
     * json encoders (generic, and inside `manticore_stdlib.o`) reach the
     * method of an application or prelude class.
     */
    public const DESCRIPTOR_JSON_FN_OFFSET = 56;

    /**
     * `ptr` — `@__mir_pvisit_<id>(ptr obj, ptr ctx, ptr cb)`, or null exactly
     * where {@see DESCRIPTOR_PROPS_FN_OFFSET} is: the same public view, but
     * walked instead of built. It calls `cb(ctx, key, cell)` once per declared
     * public property — `key` an immortal name, `cell` BORROWED for the call —
     * then `cb(ctx, null, bag)` with the dynamic bag's raw array (or 0). No
     * map is allocated, which is what an encoder walking every object of a
     * record list wants. A pure function of the class, so it coalesces.
     */
    public const DESCRIPTOR_VISIT_FN_OFFSET = 64;

    /** The compare group of every class with `#[CompareKey]` properties. */
    public const CMP_GROUP_KEYED = -1;

    // ─── Reflection metadata (`@__mc_rmeta_<id>`) ─────────────────

    /**
     * `ptr` — the class's FQN as a MIR string, at rmeta offset 0. This is the
     * DISPLAY name (what `get_class()` reports), so a reified specialization
     * says `Box$of$float`, matching the rest of the system rather than
     * inventing a second answer.
     */
    public const RMETA_NAME_OFFSET = 0;

    /** `i64` — {@see RMETA_FLAG_FINAL} … packed. */
    public const RMETA_FLAGS_OFFSET = 8;

    /**
     * `i64` — the parent's class id, or 0 for none. An ID, not a pointer: the
     * parent's rmeta may live in a DIFFERENT object file, and a cross-object
     * pointer would need a relocation the emitter cannot always form. Ids are
     * FQN hashes ({@see \Compile\Mir\Passes\LowerFromAst::stableClassId}), so
     * they are stable across modules — resolve through the registry instead.
     */
    public const RMETA_PARENT_ID_OFFSET = 16;

    /**
     * `ptr` — the parent's NAME (an immortal literal), or null for none.
     *
     * Carried alongside the id because it is what makes the parent REACHABLE:
     * the registry is name-keyed, so `getParentClass()` is
     * `__mc_refl_find(parent_name)` and needs no second lookup structure. The id
     * stays for cheap identity comparison.
     */
    public const RMETA_PARENT_NAME_OFFSET = 24;

    /** `i64` / `ptr` — the method table: count, then `[{ ptr name, i64 flags }]`. */
    public const RMETA_NMETHODS_OFFSET = 32;
    public const RMETA_METHODS_OFFSET  = 40;

    /** `i64` / `ptr` — the property table: count, then `[{ ptr name, i64 flags, ptr, i64 }]`. */
    public const RMETA_NPROPS_OFFSET = 48;
    public const RMETA_PROPS_OFFSET  = 56;

    /**
     * `ptr` — the CONSTRUCTOR trampoline `@manticore___mc_rtramp_<C>____construct`,
     * or null when the class is not instantiable / no reflection reaches it.
     * A dedicated slot rather than a method-table row because `newInstance()`
     * must work even for a class with NO user `__construct` (php still
     * constructs it), while `getConstructor()` reports null there — the two ask
     * different questions, so they read different places. Ф2 (instance
     * trampolines): the `(i64 recv, ptr args) -> i64 cell` uniform entry, called
     * with recv 0 (a ctor has no receiver).
     */
    public const RMETA_CTOR_TRAMP_OFFSET = 64;

    /** `i64` / `ptr` — the class-level ATTRIBUTE table (Ф4): count, then
     *  `[{ ptr name, ptr args_factory, ptr new_factory }]`. The factories are
     *  {@see \Compile\Mir\Passes\ReflectSynth}'s synthesized `__mc_attr_args_/
     *  new_` functions — getArguments()/newInstance() call them indirectly. */
    public const RMETA_NATTRS_OFFSET = 72;
    public const RMETA_ATTRS_OFFSET  = 80;

    /** `ptr` — the class-constants factory `__mc_consts_<C>()` (Ф5), or null when
     *  the class declares none. Returns an assoc `name => value`;
     *  getConstants()/getConstant()/hasConstant() derive from it. A synthesized
     *  factory rather than a static table because a const VALUE is an arbitrary
     *  constant expression, and there is no emit-time constant-cell builder. */
    public const RMETA_CONSTS_FN_OFFSET = 88;

    /** `ptr` — the interface-names factory `__mc_ifaces_<C>()` (Ф5), or null. It
     *  returns the class's transitive `implements` list as a `string[]`;
     *  getInterfaceNames() calls it. A factory rather than a static table keeps
     *  the string-array building on the normal path. */
    public const RMETA_IFACES_FN_OFFSET = 96;

    /** `ptr` — the declaring-file factory `__mc_cfile_<C>()`, or null: returns the
     *  path the class was declared in, as `getFileName()` reports it. */
    public const RMETA_FILE_FN_OFFSET = 104;

    /** `ptr` — the docblock / start-line factory `__mc_cdoc_<C>()`, or null. */
    public const RMETA_DOC_FN_OFFSET = 112;

    /** Bytes. Grows as fields are appended; readers must use the named
     *  offsets, never arithmetic on this. */
    public const RMETA_SIZE = 136;

    /** `i64` / `ptr` — the class-CONSTANT table: count, then one row per own
     *  constant that carries attributes (`name` + `nattrs`/`attrs` at the
     *  RMETA_ROW_* offsets). ReflectionClassConstant::getAttributes() reads it. */
    public const RMETA_NCONSTS_OFFSET = 120;
    public const RMETA_CONSTS_OFFSET  = 128;

    /** One row of the method / property tables:
     *  `{ ptr name, i64 flags, ptr tramp, i64 arity, i64 nparams, ptr params,
     *     i64 nattrs, ptr attrs }`.
     *  `tramp` is the method's uniform `(i64 recv, ptr args) -> i64 cell` entry
     *  (null = not invokable: abstract / interface); `arity`
     *  packs `required | (total << 8) | (variadic << 16)`; `params` points at a
     *  `[nparams x PARAM]` table for a method row, or a `{ type, getter, setter }`
     *  extra struct for a property row (Ф3). `nattrs`/`attrs` are the member's
     *  ATTRIBUTE table (Ф4), same `[{name, args_factory, new_factory}]` shape as
     *  the class-level one. A property row keeps tramp/arity/nparams zero. */
    public const RMETA_ROW_NAME_OFFSET   = 0;
    public const RMETA_ROW_FLAGS_OFFSET  = 8;
    public const RMETA_ROW_TRAMP_OFFSET  = 16;
    public const RMETA_ROW_ARITY_OFFSET  = 24;
    public const RMETA_ROW_NPARAMS_OFFSET = 32;
    public const RMETA_ROW_PARAMS_OFFSET  = 40;
    public const RMETA_ROW_NATTRS_OFFSET  = 48;
    public const RMETA_ROW_ATTRS_OFFSET   = 56;
    /** `ptr` — a METHOD row's declared return type (the hint as written, or null);
     *  ReflectionMethod::getReturnType() reads it. Zero on a property row. */
    public const RMETA_ROW_RETTYPE_OFFSET = 64;
    /** `ptr` — a METHOD row's declaring class name (the class that wrote the
     *  body, not the one reached through); ReflectionMethod::$class reads it. */
    public const RMETA_ROW_DECLCLASS_OFFSET = 72;
    /** `ptr` — a CLOSURE row's capture table `{ i64 n, [n x { ptr name, i64 kind }] }`
     *  (null when it captures nothing, or on any other row);
     *  ReflectionFunctionAbstract::getClosureUsedVariables() reads it. Kind codes:
     *  {@see RMETA_CAP_*}. */
    public const RMETA_ROW_CAPS_OFFSET = 80;
    public const RMETA_CAP_UNSUPPORTED = 0;
    public const RMETA_CAP_INT = 1;
    public const RMETA_CAP_FLOAT = 2;
    public const RMETA_CAP_BOOL = 3;
    public const RMETA_CAP_STRING = 4;
    public const RMETA_CAP_ARRAY = 5;
    public const RMETA_CAP_OBJECT = 6;
    public const RMETA_CAP_CELL = 7;
    /** One capture-table entry: `{ ptr name, i64 kind }`. */
    public const RMETA_CAP_ENTRY_SIZE = 16;
    public const RMETA_ROW_SIZE = 88;

    /** One parameter entry of a method's param table:
     *  `{ ptr name, ptr type, i64 flags, ptr attrs, i64 nattrs, ptr default_fn }`.
     *  `type` is the declared type name with a leading `?` / `...` stripped
     *  (empty when untyped); `flags` packs the RMETA_PARAM_* bits. Feeds
     *  ReflectionParameter / ReflectionNamedType.
     *
     *  `attrs` addresses the same RMETA_ATTR_* rows a method or property site
     *  uses — DI autowiring reads `#[Autowire]` / `#[Target]` off a PARAMETER,
     *  and the row had nowhere to say so. `default_fn` is a synthesized nullary
     *  function returning the parameter's default VALUE ({@see
     *  \Compile\Mir\Passes\ReflectSynth::paramDefaultFn}); null when the
     *  parameter has no default, which the HAS_DEFAULT flag already states. */
    public const RMETA_PARAM_NAME_OFFSET   = 0;
    public const RMETA_PARAM_TYPE_OFFSET   = 8;
    public const RMETA_PARAM_FLAGS_OFFSET  = 16;
    public const RMETA_PARAM_ATTRS_OFFSET  = 24;
    public const RMETA_PARAM_NATTRS_OFFSET = 32;
    public const RMETA_PARAM_DEFFN_OFFSET  = 40;
    /** The parameter's doc comment, '' when it has none. The prelude reads it as the "name" at `base + 48`. */
    public const RMETA_PARAM_DOC_OFFSET    = 48;
    public const RMETA_PARAM_SIZE = 56;

    /** One attribute entry (Ф4): `{ ptr name, ptr args_factory, ptr new_factory }`.
     *  The factories are {@see \Compile\Mir\Passes\ReflectSynth}'s synthesized
     *  nullary functions — getArguments()/newInstance() call them indirectly. */
    public const RMETA_ATTR_NAME_OFFSET = 0;
    public const RMETA_ATTR_ARGS_OFFSET = 8;
    public const RMETA_ATTR_NEW_OFFSET  = 16;
    /** The usage-site TARGET_* bit ReflectionAttribute::getTarget() reports. */
    public const RMETA_ATTR_TARGET_OFFSET = 24;
    /** 1 when the same attribute class appears more than once at this site. */
    public const RMETA_ATTR_REPEATED_OFFSET = 32;
    /** The \Error newInstance() must throw (bad target / repeat / non-attribute
     *  class), or null when the use is valid. Userland attributes are NOT
     *  validated at compile time by php either — the verdict is baked here and
     *  raised only when the instance is actually asked for. */
    public const RMETA_ATTR_ERR_OFFSET = 40;
    public const RMETA_ATTR_SIZE = 48;

    public const RMETA_PARAM_HAS_DEFAULT = 1;
    public const RMETA_PARAM_ALLOWS_NULL = 2;
    public const RMETA_PARAM_VARIADIC    = 4;
    public const RMETA_PARAM_PROMOTED    = 8;
    public const RMETA_PARAM_HAS_TYPE    = 16;
    public const RMETA_PARAM_BYREF       = 32;

    public const RMETA_FLAG_FINAL     = 1;
    public const RMETA_FLAG_ABSTRACT  = 2;
    public const RMETA_FLAG_INTERFACE = 4;
    public const RMETA_FLAG_ENUM      = 8;
    public const RMETA_FLAG_TRAIT     = 16;
    /** php's own class (prelude / runtime library): ReflectionClass::isInternal(). */
    public const RMETA_FLAG_INTERNAL  = 32;
    /** a backed enum (native records only: get_class_methods lists from / tryFrom). */
    public const RMETA_FLAG_BACKED    = 64;

    // Member flags — a row's `flags` word. Visibility is an enum, not a
    // bitfield: PHP has exactly one per member, and three bits that could
    // disagree would invite a state nothing can mean.
    public const RMETA_MEM_PUBLIC    = 0;
    public const RMETA_MEM_PROTECTED = 1;
    public const RMETA_MEM_PRIVATE   = 2;
    public const RMETA_MEM_VIS_MASK  = 3;
    public const RMETA_MEM_STATIC    = 4;
    public const RMETA_MEM_ABSTRACT  = 8;
    public const RMETA_MEM_FINAL     = 16;
    public const RMETA_MEM_READONLY  = 32;
    /** #[\Deprecated] on the member — ReflectionFunctionAbstract::isDeprecated(). */
    public const RMETA_MEM_DEPRECATED = 64;
    public const RMETA_MEM_HAS_DEFAULT = 128;
    /** A property row of the class that declares it, not a copy of an ancestor's. */
    public const RMETA_MEM_DECLARED_HERE = 256;
    /** A property's asymmetric `protected(set)` / `private(set)`, and a virtual hooked property. */
    public const RMETA_MEM_PROTECTED_SET = 512;
    public const RMETA_MEM_PRIVATE_SET = 1024;
    public const RMETA_MEM_VIRTUAL = 2048;

    /** `i64` — packed `rc | color | buffered`; see {@see RC_MASK}. */
    public const OBJECT_RC_WORD_OFFSET = 8;

    // ─── Vec-array header (8 bytes today, 16 after Step C) ───────

    /**
     * Today: length only (8 bytes). Step C bumps to 16 (length +
     * rc) once every unaccounted vec-byte-offset call site (raw IR
     * builds in BuiltinDispatch, array_keys / array_values, etc.)
     * routes through these constants. Until then the bump triggers
     * intermittent SIGSEGVs from the slots that still bake `+1`.
     */
    public const VEC_HEADER_SIZE = 16;

    /** `i64` — element count (entries, not buffer slots). */
    public const VEC_LENGTH_OFFSET = 0;

    /**
     * `i64` — refcount. Lives at offset 8 once Step C lands; today
     * the slot doesn't exist (`VEC_HEADER_SIZE` is still 8). Kept
     * here so call-sites can reference the eventual location while
     * the layout flip is in flight.
     */
    public const VEC_RC_OFFSET = 8;

    /** Each element is one i64 slot. */
    public const VEC_ELEMENT_SIZE = 8;

    // ─── Assoc-array header (48 bytes) ────────────────────────────

    /**
     * Pre-entry bytes. Stub (cap=0) instances skip the rc slot.
     *
     * Bumped 32 → 48 to carry a lazy hash index ({@see
     * ASSOC_NBUCKETS_OFFSET} / {@see ASSOC_BUCKETS_PTR_OFFSET}).
     * The first 32 bytes are unchanged, so every existing
     * fixed-offset header read (length / capacity / next_int / rc)
     * stays valid; only the entry base shifts, and that is computed
     * from this constant everywhere. `n_buckets == 0` means "index
     * not built yet" → the helpers fall back to the linear scan,
     * which keeps correctness even if some alloc path forgets to
     * populate the index.
     */
    public const ASSOC_HEADER_SIZE = 48;

    /** `i64` — populated entry count. */
    public const ASSOC_LENGTH_OFFSET = 0;

    /** `i64` — entry slots allocated. cap=0 ⇒ no rc field. */
    public const ASSOC_CAPACITY_OFFSET = 8;

    /** `i64` — next implicit integer key (for `$arr[] =`). */
    public const ASSOC_NEXT_INT_KEY_OFFSET = 16;

    /** `i64` — plain refcount. Not yet packed with color bits. */
    public const ASSOC_RC_OFFSET = 24;

    /**
     * `i64` — number of hash buckets (always a power of two), or 0
     * when the index has not been built. Lookups consult the index
     * only when this is non-zero.
     */
    public const ASSOC_NBUCKETS_OFFSET = 32;

    /**
     * `ptr` — side allocation of `n_buckets` i64 slots. Each slot
     * holds `entry_index + 1` (0 = empty) for open-addressed,
     * linear-probed lookup. Freed alongside the buffer in
     * `__manticore_assoc_release`; rebuilt on copy in
     * `__manticore_assoc_cow`.
     */
    public const ASSOC_BUCKETS_PTR_OFFSET = 40;

    /**
     * Build / grow the index once an assoc reaches this many live
     * entries. Below the threshold the linear scan is faster than
     * hashing + the bucket allocation, so small maps stay flat.
     */
    public const ASSOC_INDEX_THRESHOLD = 8;

    /**
     * Size of the 16-byte stub buffer an empty `[]` literal
     * allocates: `[length@0, capacity@8]` with capacity = 0. The
     * first `$arr[k] = v` reallocs the stub up to a real assoc
     * (see `__manticore_assoc_set`'s upgrade path). Distinct from
     * the full header — a stub has no rc / next_int / index slots.
     */
    public const ASSOC_STUB_SIZE = 16;

    /** Each entry tuple: kind (i64) | key (ptr) | value (i64). */
    public const ASSOC_ENTRY_SIZE = 24;

    public const ASSOC_ENTRY_KIND_OFFSET = 0;
    public const ASSOC_ENTRY_KEY_OFFSET = 8;
    public const ASSOC_ENTRY_VALUE_OFFSET = 16;

    /** Entry-kind tag values stored at `ASSOC_ENTRY_KIND_OFFSET`. */
    public const ASSOC_KIND_STRING = 0;
    public const ASSOC_KIND_INT = 1;
    public const ASSOC_KIND_DELETED = -1;

    // ─── Unified PhpArray (docs/design/memory-abi.md §4) ─────────

    /**
     * Distinct sentinel at unified-array `ptr-8`. One greater than
     * {@see ASSOC_TAG_MAGIC} so all three container kinds (obj/vec,
     * assoc, unified-array) are positively distinguishable at the
     * shared rc-routing word. Behind `--array=unified` only; while both
     * runtimes coexist (Stages 1–3) the unified array is a THIRD tag,
     * replacing the vec+assoc tags at Stage 4. See
     * `docs/design/memory-abi.md` §4.
     */
    public const ARRAY_TAG_MAGIC = 0x7E66000000000002;

    /**
     * Sentinel at `ptr-8` for an ARENA-allocated unified array (non-escaping,
     * bump-allocated, bulk-freed at scope exit). Distinct from
     * {@see ARRAY_TAG_MAGIC} so the rc helpers ({@see \Compile\Runtime\
     * UnifiedArrayRuntime} retain/release, which proceed ONLY on the heap
     * magic) bail immediately — an arena array is never rc-bumped or freed by
     * `free()`; the arena reclaims it. The grow / promote / index paths
     * detect this tag and route to the arena allocator instead of libc.
     * Behind `Debug::$arenaArrays` only. One greater than the heap tag.
     */
    public const ARRAY_TAG_ARENA = 0x7E66000000000003;

    /**
     * ONE header for every array, packed or hashed (56 bytes). The
     * structural heisenbug kill: rc lives at {@see ARRAY_RC_OFFSET} for
     * EVERY array regardless of mode, so a value can never have its rc
     * read at the wrong offset. A dedicated flags word holds the
     * PACKED/HASHED mode; nbuckets/buckets are reserved for the lazy
     * hash index (Stage 1 uses a linear scan in HASHED mode).
     */
    public const ARRAY_HEADER_SIZE = 56;

    /** `i64` — live element count (packed slots or hashed entries). */
    public const ARRAY_LENGTH_OFFSET = 0;

    /** `i64` — slot capacity (i64 slots if packed; entry slots if hashed). */
    public const ARRAY_CAPACITY_OFFSET = 8;

    /** `i64` — next implicit integer key (for `$a[] =`). */
    public const ARRAY_NEXT_INT_OFFSET = 16;

    /** `i64` — refcount. SINGLE FIXED OFFSET for all arrays. */
    public const ARRAY_RC_OFFSET = 24;

    /**
     * Saturated refcount baked into the immortal empty-array singleton
     * ({@see \Compile\Debug::$emptyArraySingleton}). Chosen so that COW's
     * `sle rc, 1` is always false (first mutation clones) and release's
     * `sle rc, 0` is always false (never freed), with enough headroom that a
     * program's retain/release drift never approaches 0 or 1. NOT -1: the
     * string immortal encoding would make COW `keep` (mutate the shared
     * singleton) and release free it — `__mir_array_cow` never reads the tag.
     */
    public const IMMORTAL_ARRAY_RC = 1 << 62;

    /**
     * `i64` — mode/flags word. Bit 0 ({@see ARRAY_FLAG_HASHED}) = the
     * buffer is in HASHED mode (24-byte entries); cleared = PACKED mode
     * (contiguous i64 values, implicit int keys). Higher bits reserved.
     */
    public const ARRAY_FLAGS_OFFSET = 32;

    /** `i64` — number of hash buckets (0 = index not built). Reserved. */
    public const ARRAY_NBUCKETS_OFFSET = 40;

    /** `ptr` — hash bucket side-array; null until the index is built. */
    public const ARRAY_BUCKETS_PTR_OFFSET = 48;

    /**
     * `i64` — PACKED mode only, the same word as {@see ARRAY_BUCKETS_PTR_OFFSET}:
     * the HEAD GAP, how many 8-byte slots of the malloc block lie in front of
     * the tag. A packed array has no bucket index (`nbuckets` stays 0, so no
     * index reader looks at this word), and every fresh header zeroes it.
     *
     * `array_shift` on a uniquely owned heap packed array writes the header
     * (and tag) one slot further on instead of moving the data: element 1
     * becomes element 0, the array pointer moves +8, capacity drops by 1 and
     * the gap grows by 1 — O(1). `array_unshift` spends the gap backwards, and
     * reallocates with front slack when there is none. The block start is
     * `ptr - 8 - gap*8`: every free of an array goes through it (release,
     * promote), and `__mir_realloc_tagged` first moves a gapped header back to
     * the block start (gap 0), reusing the freed slots as capacity when they
     * cover the request. A copy is a fresh block: copies and clones zero it.
     */
    public const ARRAY_HEAD_GAP_OFFSET = 48;

    /** Bit 0 of the flags word: HASHED mode. Cleared ⇒ PACKED. */
    public const ARRAY_FLAG_HASHED = 1;

    /**
     * Bits 1-2 of the flags word: ELEMENT REPRESENTATION, the runtime-truthful
     * record of what a release/retain/COW must do to each element — stamped as
     * elements are stored, so it travels with the array through erased aliases
     * (unlike the compile-time flavor guess). 0 = RAW scalars (no per-element
     * rc); 3 = CELL (elements are self-describing NaN-boxed cells, dropped via
     * tag dispatch). 1/2 (STR/OBJ) reserved for a later matrix collapse; unused
     * now — a concrete str/obj array keeps its specialised release variant and
     * never stamps these bits, so bits != 0 currently means CELL. Lives in the
     * low byte, so compaction's `and flags, 255` preserves it. */
    public const ARRAY_REPR_SHIFT = 1;
    public const ARRAY_REPR_MASK = 14;  // 0b111 << 1  (bits 1-3)
    // Element-repr codes stored SHIFTED into the flags word (value << SHIFT).
    // An erased homogeneous array (the array-repr-conflict check forces a
    // heterogeneous one to vec[cell], so a vec[unknown] here is single-kind)
    // stamps the matching code at each element store; release/retain/COW read
    // it and drop/co-own by kind. 0 = RAW scalars (no per-element rc).
    public const ARRAY_REPR_STR  = 2;   // 1<<1 — raw string ptrs → __mir_rc_release_str
    public const ARRAY_REPR_OBJ  = 4;   // 2<<1 — raw obj ptrs → __mir_rc_release
    public const ARRAY_REPR_ARR  = 6;   // 3<<1 — raw nested arrays → __mir_array_release
    public const ARRAY_REPR_CELL = 8;   // 4<<1 — boxed cells → __mir_cell_drop (tag dispatch)
    /**
     * 5<<1 — raw CLOSURE-slot words, each env holding one count this buffer
     * took (v11). A `Closure`/`callable` element has no hint of its own (the
     * hint nibble is full, and a closure env must not decode as an object), so
     * its slots used to take a count on every store and give it back never.
     * The owner is this repr, never the static element type, because a
     * `callable` slot also carries words that are NOT envs (a function-name
     * string, an `[obj, 'm']` array) and builders copy closure words without
     * counting them: only a buffer whose every closure word is counted may
     * say so. Stamped by a closure-element store only when it is the buffer's
     * sole element or the buffer already says CLO ({@see
     * \Compile\Runtime\UnifiedArrayRuntime::emitCloStamp}), and by a closure
     * literal. Dropped / co-owned through `__mir_closure_release` /
     * `__mir_closure_retain`, which leave every non-env word alone. Only read
     * while the hint is 0: a described buffer is owned by its hint.
     *
     * ⚠ "Non-env" is decided by a HEURISTIC, not a type: the helpers read the
     * word at `p-32` and compare it with {@see CLOSURE_TAG_MAGIC}. A string's
     * `hash@-32` or the allocator bytes before an array are read too; a false
     * positive needs those 8 bytes to equal the exact magic. Words that are no
     * plain heap address (null, < 64 KiB, NaN-tagged) are refused unread. */
    public const ARRAY_REPR_CLO  = 10;

    /**
     * Bits 4-6: the ELEMENT-KIND HINT — what the elements ARE, with no claim
     * about who owns them. The repr bits above cannot answer that question:
     * they mean "this array drops its elements", which is exactly what the sort
     * family relies on being FALSE (uasort moves elements into a fresh buffer
     * and writes it back without retaining, so a stamped source would free the
     * strings the result still points at). A CONCRETE-element array therefore
     * stamps only the hint — its release keeps using the typed flavor — and an
     * erased reader can still decode an element it finds through a cell channel
     * ({@see UnifiedArrayRuntime::emitBoxByRepr}). Also in the low byte, so
     * compaction's `and flags, 255` preserves it.
     *
     * The scalar codes (INT/FLOAT/BOOL) make the decode TOTAL: without them a
     * raw `vec[int]` element found through a cell channel is a tag-0 word
     * (the erased-element channel of docs/design/value-channels.md). Hint 0
     * is then only an EMPTY or never-stamped buffer, passed through as is.
     */
    public const ARRAY_ELEM_HINT_MASK  = 112;  // 0b111 << 4
    public const ARRAY_ELEM_HINT_STR   = 16;   // 1<<4 — raw string pointers
    public const ARRAY_ELEM_HINT_OBJ   = 32;   // 2<<4 — raw object pointers
    public const ARRAY_ELEM_HINT_ARR   = 48;   // 3<<4 — raw nested arrays
    public const ARRAY_ELEM_HINT_CELL  = 64;   // 4<<4 — already self-describing
    public const ARRAY_ELEM_HINT_INT   = 80;   // 5<<4 — raw i64
    public const ARRAY_ELEM_HINT_FLOAT = 96;   // 6<<4 — raw double bits
    public const ARRAY_ELEM_HINT_BOOL  = 112;  // 7<<4 — raw 0/1

    /**
     * Bits 8-35 of the flags word: the TOMBSTONE COUNTER (how many KIND_DELETED
     * entries the buffer carries). It used to run to bit 63; it is now bounded
     * so the INTERNAL POINTER can live above it. Every read must mask — an
     * unmasked `flags >> 8` sees the pointer as tombstones, and
     * `__mir_array_live_len` COMPACTS whenever that is non-zero, so a moved
     * pointer would compact the array on every foreach/count.
     *
     * 2^28 tombstones is ~268M dead entries in ONE buffer; live_len compacts
     * long before that.
     */
    public const ARRAY_TOMB_SHIFT = 8;
    public const ARRAY_TOMB_BITS  = 28;
    /** `((1 << 28) - 1)` — apply AFTER shifting right by {@see ARRAY_TOMB_SHIFT}. */
    public const ARRAY_TOMB_VALUE_MASK = 268435455;
    /** The tombstone field in place, for clearing it without touching the rest. */
    public const ARRAY_TOMB_FIELD_MASK = 68719476480;   // 0xFFFFFFF << 8

    /**
     * Bits 36-63 of the flags word: the INTERNAL POINTER (php's
     * `HashTable::nInternalPointer`) — the PHYSICAL entry index that
     * `current`/`key`/`next`/`prev`/`reset`/`end` walk. Stored +1 so that a
     * zeroed header (and every array built by an older generation) reads as
     * "position 0", and so the whole field being 0 is a valid initial state.
     *
     * It rides the HEADER, not a side table, because php's pointer is part of
     * the array VALUE: a COW clone memcpy's the header, so the position copies
     * with the value exactly as Zend's does, and a write separates first.
     */
    public const ARRAY_PTR_SHIFT = 36;
    /** `((1 << 28) - 1)` — apply AFTER shifting right by {@see ARRAY_PTR_SHIFT}. */
    public const ARRAY_PTR_VALUE_MASK = 268435455;
    /** The pointer field in place. */
    public const ARRAY_PTR_FIELD_MASK = -68719476736;   // 0xFFFFFFF << 36

    /**
     * Everything BELOW the pointer field — what compaction keeps. Compaction
     * renumbers entries, so it resets the tombstone count and REMAPS the pointer;
     * `and flags, 255` is the reset, the pointer is written back after it.
     */
    public const ARRAY_FLAGS_LOW_MASK = 255;

    /** PACKED mode: each value is one i64 slot at data+i*8. */
    public const ARRAY_PACKED_ELEMENT_SIZE = 8;

    /** HASHED mode: entry tuple kind (i64) | key (ptr/i64) | value (i64). */
    public const ARRAY_ENTRY_SIZE = 24;
    public const ARRAY_ENTRY_KIND_OFFSET = 0;
    public const ARRAY_ENTRY_KEY_OFFSET = 8;
    public const ARRAY_ENTRY_VALUE_OFFSET = 16;

    /** Entry-kind tags at {@see ARRAY_ENTRY_KIND_OFFSET}. */
    public const ARRAY_KIND_STRING = 0;
    public const ARRAY_KIND_INT = 1;
    public const ARRAY_KIND_DELETED = -1;

    // ─── rc_word packing (object header offset 8) ─────────────────

    /**
     * Low 32 bits hold the signed rc value. Trial-deletion (the
     * Bacon-Rajan cycle collector) can drive it negative; reads
     * sign-extend from bit 31 (`shl RC_SIGN_SHIFT` + `ashr RC_SIGN_SHIFT`).
     */
    public const RC_MASK = 0x00000000FFFFFFFF;

    /** Shift pair that sign-extends the rc field out of the whole word. */
    public const RC_SIGN_SHIFT = 32;

    /**
     * Bits 32-55: the object's slot in the cycle collector's root buffer while
     * it is buffered, so a buffered object that dies is swap-removed in O(1)
     * and freed at once instead of staying behind as a dead shell.
     * {@see CC_SLOT_NONE} marks a slot past the field's range (the object then
     * dies the old way, {@see COLOR_DEAD}). Meaningless while not buffered.
     */
    public const CC_SLOT_SHIFT = 32;
    public const CC_SLOT_MASK = 0x00FFFFFF00000000;
    public const CC_SLOT_NONE = 0xFFFFFF;

    /** Bits 56-60 hold the color ({@see COLOR_BLACK} .. {@see COLOR_GREEN}). */
    public const COLOR_MASK = 0x1F00000000000000;

    /**
     * Bit 61: the object survived a cycle collection and belongs to the OLD
     * generation. A young collection does not traverse an old object; it only
     * counts the edges into it, so an object it frees has no reference from
     * any old object (docs/memory.md). Outside {@see COLOR_MASK}, so recoloring
     * keeps it; it also picks the root buffer the slot field indexes.
     */
    public const CC_OLD_MASK = 0x2000000000000000;

    /**
     * Bit 62: `__destruct` already ran. php calls a destructor ONCE; an object
     * its destructor resurrected (stored `$this` somewhere) is later freed
     * without a second call. Outside {@see COLOR_MASK}, so recoloring keeps it.
     */
    public const DTOR_CALLED_MASK = 0x4000000000000000;

    /** Bit 63 is the `buffered` (cc candidate list membership) flag. */
    public const BUFFERED_MASK = \PHP_INT_MIN;

    /** Shift to land color in bits 0..6 (after a mask). */
    public const COLOR_SHIFT = 56;

    /** Mask that preserves rc + buffered, clears color. */
    public const COLOR_CLEAR_MASK = ~self::COLOR_MASK;

    /** Mask that preserves rc + color, clears buffered. */
    public const BUFFERED_CLEAR_MASK = \PHP_INT_MAX;

    // ─── Color values (Bacon-Rajan) ───────────────────────────────

    public const COLOR_BLACK = 0;
    public const COLOR_PURPLE = 1;
    public const COLOR_GRAY = 2;
    public const COLOR_WHITE = 3;

    /** A buffered root whose count reached zero outside a collection while its
     *  slot was {@see CC_SLOT_NONE}: already DROPPED (destructor run, children
     *  released) the moment it died, as php frees it; only its SHELL waits in
     *  the root buffer for the collector. */
    public const COLOR_DEAD = 4;

    /** Never a cycle member: its class is acyclic in the collector's class
     *  graph, so `cc_add_root` leaves it unbuffered (Bacon-Rajan's green, php's
     *  GC_NOT_COLLECTABLE). Set on the first decrement that would buffer it;
     *  the collector may recolor it like a black object. */
    public const COLOR_GREEN = 5;

    // ─── Blocking-offload job record ──────────────────────────────

    /**
     * Blocking-offload job record, shared by the IR pool worker and stdlib Offload.php
     * (mirrored there as `__MC_OFF_*`). A new op needs the worker arm, the mirror and
     * the inline twin; `php tools/check_offload_abi.php` fails on any drift.
     */
    public const OFFLOAD_JOB_SIZE = 64;
    public const OFFLOAD_OP = 0;
    public const OFFLOAD_ARG0 = 8;
    public const OFFLOAD_RET = 48;
    public const OFFLOAD_ERR = 56;
    public const OFFLOAD_OP_NOP = 0;
    public const OFFLOAD_OP_FOPEN = 1;
    public const OFFLOAD_OP_FREAD = 2;
    public const OFFLOAD_OP_FWRITE = 3;
    public const OFFLOAD_OP_FFLUSH = 4;
    public const OFFLOAD_OP_FCLOSE = 5;
    public const OFFLOAD_OP_FSYNC = 6;
    public const OFFLOAD_OP_STAT = 7;
    public const OFFLOAD_OP_LSTAT = 8;
    public const OFFLOAD_OP_OPENDIR = 9;
    public const OFFLOAD_OP_READDIR = 10;
    public const OFFLOAD_OP_CLOSEDIR = 11;
    public const OFFLOAD_OP_UNLINK = 12;
    public const OFFLOAD_OP_RENAME = 13;
    public const OFFLOAD_OP_MKDIR = 14;
    public const OFFLOAD_OP_RMDIR = 15;
    public const OFFLOAD_OP_GETADDRINFO = 16;
    public const OFFLOAD_OP_OPEN = 17;
    public const OFFLOAD_OP_READDIR_NAME = 18;
    public const OFFLOAD_OP_SCANDIR = 19;

    /**
     * Native fixed-width buffer (SplFixedArray, Manticore\Ds\*): a malloc'd
     * block reached through an int handle (its address).
     * [len i64 | cap i64 | kind i32 | flags i32 | data…]; element width by
     * kind (BIT packs 64 per i64 word; CELL = one 8-byte cell word that the
     * slot owns). Slots in [len, cap) are zero / null cells.
     */
    public const BUF_LEN_OFFSET = 0;
    public const BUF_CAP_OFFSET = 8;
    public const BUF_KIND_OFFSET = 16;
    public const BUF_FLAGS_OFFSET = 20;
    public const BUF_DATA_OFFSET = 24;
    public const BUF_KIND_I8 = 1;
    public const BUF_KIND_I16 = 2;
    public const BUF_KIND_I32 = 3;
    public const BUF_KIND_I64 = 4;
    public const BUF_KIND_U8 = 5;
    public const BUF_KIND_U16 = 6;
    public const BUF_KIND_U32 = 7;
    public const BUF_KIND_F32 = 8;
    public const BUF_KIND_F64 = 9;
    public const BUF_KIND_BIT = 10;
    public const BUF_KIND_CELL = 11;
    /** Raw 64 bits read as an unsigned value (`UInt64Array`); stored like I64. */
    public const BUF_KIND_U64 = 12;

    // Manticore\Ds hash table (Map / Set). A header block owns two arrays:
    // entries (insertion order) and index (u32 slots, open addressing).
    public const HMAP_LEN_OFFSET     = 0;   // live entries
    public const HMAP_USED_OFFSET    = 8;   // entries written, tombstones included
    public const HMAP_CAP_OFFSET     = 16;  // entry capacity
    public const HMAP_MASK_OFFSET    = 24;  // index slots - 1 (power of two minus one)
    public const HMAP_FLAGS_OFFSET   = 32;  // bit 0: set (no value column)
    public const HMAP_EPOCH_OFFSET   = 40;  // bumped by compaction and clear
    public const HMAP_ENTRIES_OFFSET = 48;  // ptr
    public const HMAP_INDEX_OFFSET   = 56;  // ptr
    public const HMAP_HEADER_SIZE    = 64;
    public const HMAP_FLAG_SET       = 1;
    public const HMAP_ENTRY_HASH     = 0;   // i64; HMAP_TOMB_HASH marks a tombstone
    public const HMAP_ENTRY_KEY      = 8;   // tagged cell
    public const HMAP_ENTRY_VAL      = 16;  // tagged cell (absent for a set)
    public const HMAP_ENTRY_SIZE_MAP = 24;
    public const HMAP_ENTRY_SIZE_SET = 16;
    public const HMAP_TOMB_HASH      = -1;  // live hashes are masked to 63 bits
    public const HMAP_SLOT_EMPTY     = -1;  // u32 0xFFFFFFFF
    public const HMAP_SLOT_DEAD      = -2;  // u32 0xFFFFFFFE: deleted slot, probes continue past it; an insert may reuse it
    public const HMAP_MIN_CAP        = 8;
    /**
     * The string hash baked into a literal's header at {@see STRING_HASH_OFFSET} —
     * MUST match __mir_array_hash_str and __mc_refl_hash exactly: FNV-1a (basis
     * 0xCBF29CE484222325, prime 0x100000001B3) over little-endian 8-byte words,
     * then the tail bytes, then murmur's fmix64, cut to {@see STRING_HASH_MASK}. PHP's `*` overflows to float, so
     * the multiply goes through {@see mulmod64} — exact under BOTH the Zend
     * bootstrap and the native self-build.
     */
    public static function stringHash(string $s): int
    {
        $h = -3750763034362895579; // 0xCBF29CE484222325 as signed i64
        $n = \strlen($s);
        $i = 0;
        // Eight bytes a step, little-endian — the runtime loads an unaligned i64.
        while ($i + 8 <= $n) {
            $w = 0;
            for ($k = 7; $k >= 0; $k = $k - 1) { $w = ($w << 8) | \ord($s[$i + $k]); }
            $h = self::mulmod64($h ^ $w, 1099511628211);
            $i = $i + 8;
        }
        for (; $i < $n; $i = $i + 1) {
            $h = self::mulmod64($h ^ \ord($s[$i]), 1099511628211);
        }
        // fmix64: a word step leaves the LOW bits — the bucket index — blind to
        // a word's upper bytes, so everything is folded down before use.
        $h = $h ^ (($h >> 33) & 0x7FFFFFFF);
        $h = self::mulmod64($h, -49064778989728563);
        $h = $h ^ (($h >> 33) & 0x7FFFFFFF);
        $h = self::mulmod64($h, -4265267296055464877);
        $h = $h ^ (($h >> 33) & 0x7FFFFFFF);
        return $h & self::STRING_HASH_MASK;
    }

    /** The header word at {@see STRING_HASH_OFFSET} of a string baked into the binary: its hash and what is known about its bytes. */
    public static function stringHeaderWord(string $s): int
    {
        $h = self::stringHash($s);
        if (\preg_match('/^[\x00-\x7F]*+$/D', $s) === 1) {
            return $h | self::STRING_UTF8_VALID | self::STRING_UTF8_ASCII;
        }
        return \preg_match('//u', $s) === 1 ? $h | self::STRING_UTF8_VALID : $h;
    }

    /** (a * b) mod 2^64, exact (no float overflow) — 16-bit limb multiply. */
    private static function mulmod64(int $a, int $b): int
    {
        $a0 = $a & 0xFFFF; $a1 = ($a >> 16) & 0xFFFF; $a2 = ($a >> 32) & 0xFFFF; $a3 = ($a >> 48) & 0xFFFF;
        $b0 = $b & 0xFFFF; $b1 = ($b >> 16) & 0xFFFF; $b2 = ($b >> 32) & 0xFFFF; $b3 = ($b >> 48) & 0xFFFF;
        $c0 = $a0 * $b0;
        $c1 = $a0 * $b1 + $a1 * $b0;
        $c2 = $a0 * $b2 + $a1 * $b1 + $a2 * $b0;
        $c3 = $a0 * $b3 + $a1 * $b2 + $a2 * $b1 + $a3 * $b0;
        $r0 = $c0 & 0xFFFF;
        $k1 = ($c0 >> 16) + $c1; $r1 = $k1 & 0xFFFF;
        $k2 = ($k1 >> 16) + $c2; $r2 = $k2 & 0xFFFF;
        $k3 = ($k2 >> 16) + $c3; $r3 = $k3 & 0xFFFF;
        $low = $r0 | ($r1 << 16) | ($r2 << 32);   // < 2^48
        $hiLow = ($r3 & 0x7FFF) << 48;            // < 2^63 (no overflow)
        $bit63 = (($r3 >> 15) & 1) << 63;         // 0 or PHP_INT_MIN
        return $low | $hiLow | $bit63;
    }

    /** An enum case singleton's ordinal word (descriptor at +0). */
    public const ENUM_ORDINAL_OFFSET = 16;

    /**
     * Spread-bind descriptor: a `[N x i64]` constant the module's spread binder reads to bind an
     * erased `...$pack` to a known callee's fixed parameters ({@see
     * \Compile\Mir\Passes\EmitLlvmCalls::spreadBindHelper}). Named by content. Header words, then
     * {@see SPREAD_BIND_SLOT_WORDS} words per parameter: `{ info, name, default }`, `name` a string pointer
     * (the parameter's name when the pack may carry string keys) or 0, `default` the word an
     * omitted parameter takes when {@see SPREAD_BIND_HAS_DEFAULT} is set.
     */
    public const SPREAD_BIND_COUNT    = 0;   // parameters bound (out words)
    public const SPREAD_BIND_FLAGS    = 1;
    public const SPREAD_BIND_BK_NAMES = 2;   // ptr [n x ptr] for the unknown-name check, or 0
    public const SPREAD_BIND_BK_COUNT = 3;
    public const SPREAD_BIND_ACE_MSG  = 4;   // ptr: ArgumentCountError text, or 0
    public const SPREAD_BIND_SLOTS    = 5;
    public const SPREAD_BIND_SLOT_WORDS = 3;
    public const SPREAD_BIND_FLAG_KEYED = 1;       // look the named parameters up among string keys
    public const SPREAD_BIND_FLAG_CHECK_NAMES = 2; // no variadic: an unbound key is an Error
    /** info: bits 0-7 kind, bit 8 required, bit 9 deref first, bit 10 has default, bits 16+ array conform code. */
    public const SPREAD_BIND_KIND_MASK = 255;
    public const SPREAD_BIND_REQUIRED = 256;
    public const SPREAD_BIND_DEREF = 512;
    public const SPREAD_BIND_HAS_DEFAULT = 1024;
    public const SPREAD_BIND_CONFORM_SHIFT = 16;
    public const SPREAD_BIND_KIND_NONE = 0;
    public const SPREAD_BIND_KIND_BOOL = 1;
    public const SPREAD_BIND_KIND_INT = 2;
    public const SPREAD_BIND_KIND_FLOAT = 3;
    public const SPREAD_BIND_KIND_ENUM = 4;
    public const SPREAD_BIND_KIND_STRING = 5;
    public const SPREAD_BIND_KIND_CALLABLE = 6;
    public const SPREAD_BIND_KIND_PTR = 7;

    /**
     * Trampoline-bind descriptor ({@see \Compile\Mir\Passes\EmitLlvmCalls::trampBindHelper}):
     * `[N x i64]`, the argument count, then {@see TRAMP_BIND_SLOT_WORDS} words per argument:
     * `{ info, __mc_pdef_* factory pointer or 0, trace-site name pointer or 0 }`.
     */
    public const TRAMP_BIND_SLOT_WORDS = 3;
    public const TRAMP_BIND_OPTIONAL = 1;  // the pack may lack it: the factory supplies it, a present one is retained
    public const TRAMP_BIND_DECODE = 2;    // decode the element by its buffer's hint
    public const TRAMP_BIND_DEREF = 4;     // see through a reference element
}
