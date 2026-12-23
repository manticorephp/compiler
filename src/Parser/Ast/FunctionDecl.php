<?php

namespace Parser\Ast;

/**
 * Function declaration (phase-1 shape).
 *
 * Does not yet carry attributes, by-ref return, generic hints, or
 * doc-comments — those land as later phases extend the parser.
 */
final class FunctionDecl
{
    /**
     * @param Param[] $params
     * @param AttributeNode[] $attributes
     */
    /** @var array<string, string> the file's `use` imports: docblock type names resolve against them */
    public array $useAliases = [];

    public function __construct(
        public readonly string $name,
        public readonly array $params,
        public readonly ?string $returnType,
        public ?Block $body,
        public readonly Span $span,
        public readonly bool $returnsByRef = false,
        public readonly ?string $docComment = null,
        public readonly array $attributes = [],
        public ?LazyBody $lazyBody = null,
        /** The body calls func_get_args() / func_get_arg() / func_num_args() ({@see MethodDecl::$countsArgs}). */
        public readonly bool $countsArgs = false,
    ) {}
}
