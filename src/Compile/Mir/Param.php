<?php

namespace Compile\Mir;

final class Param
{
    /** Declared `array` (bare) or a typed array param. A by-value copy-on-entry
     *  separates it when the body mutates it in place (PHP value semantics),
     *  even after a bare `array` hint erased the element type to unknown. */
    public bool $arrayHinted = false;

    /** A by-ref param marked `#[RefOut]`: pure output, safe to auto-vivify
     *  at the caller. Serialized into the interface `.sig`. */
    public bool $refOut = false;

    /** The param's array type came from an ELEMENT-ONLY doc form (`T[]` or
     *  `array<V>`), which in php commits the element and says NOTHING about the
     *  keys — `array<K, V>` is the spelling that commits a key type. It lowers
     *  to a packed vec because that is what such an array almost always is, but
     *  the commitment is OURS: a call site handing it a string-keyed array is
     *  correct php, and {@see Passes\InferTypes::scanDocListKeyPromote} moves
     *  the param to the tagged key channel rather than refusing the program. */
    public bool $docList = false;

    /** An `array` param marked `#[CellArg]`: the callee consumes element VALUES,
     *  so a concrete-element array arg must be cellified (each element boxed) at
     *  the call site. Serialized into the interface `.sig`. */
    public bool $cellArg = false;

    /** A by-ref variadic `&...$xs`: the param itself is a by-value pack of
     *  REFERENCES (byRef false). Serialized into the `.sig` as `byref` so a
     *  caller in another module packs references too. */
    public bool $refPack = false;

    public function __construct(
        public readonly string $name,
        public Type $type,
        public readonly bool $byRef = false,
        public readonly bool $variadic = false,
        // Pre-lowered default value (constant expr) for an optional param.
        // Used to pad omitted trailing args at a call site whose receiver
        // class only resolves after InferTypes (typed method calls).
        public readonly ?Node $default = null,
    ) {}

    /**
     * This param's ELEMENT type is the compiler's own GUESS, read out of how the
     * BODY uses the elements ({@see Passes\InferScans::scanParamElements} —
     * `(string) $elem`, a concat, a char subscript) rather than from a hint, a
     * doc form, or a call site.
     *
     * A guess is worth making and worth WITHDRAWING. When call sites then prove
     * they disagree with EACH OTHER, no single concrete element can be right,
     * and {@see Passes\InferScans::scanCallSiteArrayElems} puts the element back
     * to erased rather than leaving the guess for TypeCheck to refuse. Only a
     * guess is withdrawn: a declared type, or one the call sites agreed on, is
     * knowledge rather than a hypothesis.
     *
     * ⚠ Declared AFTER the constructor deliberately. Property order IS the
     * object layout, and the promoted constructor parameters are declared at the
     * constructor's position — a plain property added above it shifts every one
     * of them by a slot.
     */
    public bool $elemGuessed = false;

    /**
     * The body-usage guess for this param was WITHDRAWN because call sites
     * disagreed with each other, and must not be made again.
     *
     * Without this the two scans fight: {@see Passes\InferScans::scanCallSiteArrayElems}
     * puts the element back to erased, {@see Passes\InferScans::scanParamElements}
     * sees an erased element on the next iteration and re-guesses `vec[string]`,
     * and whichever ran last decides — in practice the guess, so the conflict
     * came straight back. Inference iterates to a fixpoint, so every retraction
     * it makes has to be MONOTONE or it is not a retraction at all.
     */
    public bool $elemGuessWithdrawn = false;

    /** A typed scalar by-ref param ({@see Passes\InferScans::scanRefParamRetype}) widened to a cell because its body stores another kind. Unlike the uniform closure ABI cell, its callers hand it a cell slot, so even a closure boxes the stores. Declared after the constructor: property order is layout. */
    public bool $retypedByRef = false;

    /**
     * The ERASED type this param had before {@see Passes\InferScans::scanCallSiteArrayElems}
     * refined its element from the call sites it could observe. A site whose
     * argument was still erased counts as no evidence, so the refinement is a
     * claim about the sites SEEN — and when that site later types to a different
     * element the claim is refuted, and the param goes back to this type (for
     * Monomorphize to clone per caller) instead of standing for TypeCheck to
     * refuse: `array_reverse(rules())` next to `array_reverse(dirs())`.
     */
    public ?Type $siteRefinedFrom = null;

    /** The call-site refinement above was withdrawn; never made again (the
     *  same monotone rule as {@see $elemGuessWithdrawn}). */
    public bool $siteRefineWithdrawn = false;

    /** The array type of this param comes from a DOCBLOCK alone (no native type). php does not enforce
     *  a docblock, so a body that casts the param with `(array)` is expecting a non-array (an object row
     *  handed to `newFromBuilder($attributes)`); {@see Passes\InferTypes::withdrawDocArrayClaims}. */
    public bool $docOnly = false;

    /** A by-ref param whose callee KEEPS a reference to it past the call (stores it, aliases it into a
     *  kept reference, captures it, forwards it to a keeper): {@see Passes\VivifyRefArgs::computeRefStoring},
     *  a fixpoint over the module, conservative for dispatch. The caller's slot must then be a counted box. */
    public bool $refKept = false;

    /** The declared hint admits null (`?T`, `T|null`, `mixed`, none): a null argument is not a TypeError even when
     *  the slot's type is a non-null scalar (`?string` lowers to `string`, null being the null pointer). Read by the
     *  native backend's typed boundaries; appended, never reordered. */
    public bool $nullHinted = false;

    /** A {@see Passes\Monomorphize} clone's specialization dimension: its type is the key the clone was cut for
     *  (the call sites' repr), so the call-site element scan never re-refines it. Appended, never reordered. */
    public bool $monoDim = false;

    /** The ELEMENT type of this array param is a docblock claim (`@param int[] $x`, `array<string, Foo>`) over a bare
     *  `array` or no native type, in a user function. php does not check it; this compiler does: no call site floors
     *  or re-refines it, and an argument whose values break it meets the typed boundary (TypeError at the site).
     *  Cleared for prelude and imported bodies ({@see Passes\InferTypes::withdrawDocArrayClaims}). Appended, never reordered. */
    public bool $docElemClaim = false;

    /** The claimed array type itself ({@see $docElemClaim}): kept when a cell site floors the param to cell elements,
     *  so the callee checks the claim at entry (EmitLlvm, `__mir_claim_check`). Appended, never reordered. */
    public ?Type $docClaim = null;
    /** {@see \Parser\Ast\Param::$nullRejectHint}. */
    public string $nullRejectHint = '';

    /** The param's OBJECT class comes from its docblock alone (`@param Foo $x`, no native hint). php checks no docblock, so a
     *  call site handing a class that is not a Foo breaks the claim: {@see Passes\TypeCheck::dropClassClaim} widens it to a cell.
     *  Appended, never reordered. */
    public bool $docClassClaim = false;
}
