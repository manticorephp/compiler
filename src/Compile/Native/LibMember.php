<?php

namespace Compile\Native;

/** A member of a {@see LibClass}, as written in the library's source ({@see LibSource}). */
final class LibMember
{
    /** a property: its default as written ('' = none) */
    public string $default = '';
    /** a method: the parameter list, promotions taken out */
    public string $params = '';
    /** a method: the return type as written ('' = none) */
    public string $ret = '';
    /** a method declares no body */
    public bool $bare = false;
    /** a method names the called class, or calls a static one that does by a name that passes it on ({@see LibSource::rebind}) */
    public bool $lateBound = false;
    /** a method: its body's tokens in file {@see $file} */
    public int $from = 0;
    public int $to = 0;
    public int $file = 0;
    /** Its doc comment as written, the lines it starts and ends at (0: a promoted parameter's property) */
    public string $doc = '';
    public int $line = 0;
    public int $endLine = 0;
    /** a property: what promoted it, `public` … ('' = declared) */
    public string $promoted = '';
    /** a function with attributes: its body as written (a binding's is published) */
    public string $body = '';
    /** @var string[] a method's parameters: `&` by reference, `...` variadic, then the name with its `$` */
    public array $args = [];

    /**
     * @param string $kind  const, case, prop, method
     * @param string $mods  attributes and modifiers, as written
     * @param string $type  a property's type; a const's or case's whole declaration
     * @param string $vis   public, protected, private
     */
    public function __construct(
        public string $kind,
        public string $name,
        public string $mods,
        public string $type,
        public string $vis,
        public bool $static = false,
        public bool $final = false,
        public bool $readonly = false,
    ) {
    }
}
