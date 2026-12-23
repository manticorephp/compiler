<?php

namespace Parser\Ast;

/**
 * Class / interface / trait / enum declaration.
 *
 * `kind` distinguishes the four forms:
 *   'class' | 'interface' | 'trait' | 'enum'
 *
 * For an enum, `enumBackingType` is non-null iff the enum is backed
 * (`enum Color: string`). `cases` lists enum cases; properties/methods/
 * consts work as for classes.
 */
final class ClassDecl
{
    /**
     * @param string[]        $implements        FQN list (empty for interface/trait)
     * @param string[]        $extends           FQN list (interfaces extend many, classes at most one)
     * @param AttributeNode[] $attributes
     * @param PropertyDecl[]  $properties
     * @param MethodDecl[]    $methods
     * @param ConstDecl[]     $consts
     * @param EnumCase[] $cases  enum case name + optional value
     * @param string[]        $uses              names of traits the class mixes in
     * @param TraitAdaptation[] $traitAdaptations
     * @param array<string, string> $useDocs trait name => docblock on its `use` line
     * @param ErrorMember[] $errorMembers
     */
    /** @var array<string, string> the file's `use` imports: docblock type names resolve against them */
    public array $useAliases = [];

    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly array $extends,
        public readonly array $implements,
        public array $attributes,
        public array $properties,
        public readonly array $methods,
        public array $consts,
        public array $cases,
        public readonly bool $isFinal,
        public readonly bool $isAbstract,
        public readonly bool $isReadonly,
        public readonly ?string $enumBackingType,
        public readonly Span $span,
        public array $uses = [],
        /**
         * Trait `use A, B { … }` conflict-resolution adaptations. The `@var`
         * element type is REQUIRED: without it the bare-`array` element erases,
         * so a lowering read of `$a->kind` lands on a wrong offset (garbage).
         * @var TraitAdaptation[]
         */
        public array $traitAdaptations = [],
        /** The docblock preceding the declaration — carries `@template T`. */
        public readonly ?string $docComment = null,
        /**
         * Trait name → the docblock on its `use` line, which carries the binding
         * for a generic trait: `/** @use Items<string> *\/ use Items;`.
         * @var array<string, string>
         */
        public array $useDocs = [],
        public array $errorMembers = [],
        /** The line of the closing `}`; 0 when unknown. */
        public readonly int $endLine = 0,
    ) {}
}
