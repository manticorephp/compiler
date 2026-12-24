<?php

namespace Parser\Ast;

/**
 * Function or method parameter.
 *
 * Carries name, optional type hint, optional default value, and
 * promotion / by-ref / variadic / readonly flags. When `$promoted` is
 * non-empty the parameter doubles as a class property declaration —
 * constructor property promotion.
 */
final class Param
{
    /** A by-ref param marked `#[RefOut]`: pure output, safe to auto-vivify
     *  at the caller. Carried across the interface `.sig` (param attributes
     *  themselves do not survive the sig round-trip). */
    public bool $refOut = false;

    /** An `array` param marked `#[CellArg]`: the callee consumes element values,
     *  so a concrete-element array arg is cellified at the call site. Carried
     *  across the interface `.sig` (param attributes don't survive it). */
    public bool $cellArg = false;

    /**
     * @param AttributeNode[] $attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $typeHint,
        public readonly ?Expr $default,
        public readonly bool $byRef,
        public readonly bool $variadic,
        /** Visibility for promoted properties: '', 'public', 'protected', 'private'. */
        public readonly string $promoted,
        public readonly bool $promotedReadonly,
        public readonly array $attributes,
        public readonly Span $span,
        /** The param's own docblock: a promoted param's inline `@var` ({@see \Analyze\DocType::promotedVar}). */
        public readonly ?string $docComment = null,
        public readonly string $promotedSetVisibility = '',
    ) {}

    /** The declared hint of a parameter that refuses null (`string`, `int|float`), '' otherwise: php 9's
     *  TypeError for null into an internal function names it. Carried across the `.sig` (#751). */
    public string $nullRejectHint = '';
}
