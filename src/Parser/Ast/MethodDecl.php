<?php

namespace Parser\Ast;

/**
 * Class method declaration.
 *
 * Body is null for abstract/interface methods. The `params` array reuses
 * {@see Param} but with extra promotion/visibility metadata captured in
 * the parser pass that lowers class bodies.
 */
final class MethodDecl
{
    /**
     * @param Param[]         $params
     * @param AttributeNode[] $attributes
     */
    /** @var array<string, string> the file's `use` imports: docblock type names resolve against them */
    public array $useAliases = [];

    public function __construct(
        public readonly string $name,
        public readonly string $visibility,
        public readonly bool $isStatic,
        public readonly bool $isFinal,
        public readonly bool $isAbstract,
        public readonly array $params,
        public readonly ?string $returnType,
        public ?Block $body,
        public readonly array $attributes,
        public readonly Span $span,
        public readonly bool $returnsByRef = false,
        public readonly ?string $docComment = null,
        public ?LazyBody $lazyBody = null,
        /** The line of the closing `}` (or `;`); 0 when unknown. */
        public readonly int $endLine = 0,
        /** The body calls func_get_args() / func_get_arg() / func_num_args(): it observes how many arguments it was given. */
        public readonly bool $countsArgs = false,
    ) {}
}
