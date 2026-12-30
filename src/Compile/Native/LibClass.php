<?php

namespace Compile\Native;

/** A class, interface or enum a library's source declares ({@see LibSource}); a function (kind `function`), its one member. */
final class LibClass
{
    /** @var LibMember[] */
    public array $members = [];
    /** The class uses a trait */
    public bool $traits = false;
    /** Declared inside a block or a body ({@see LibSource::nested}) */
    public bool $nested = false;
    /** The methods {@see LibSource::rebind} adds, as source */
    public string $added = '';
    /** The token of its closing brace, in file {@see $file} */
    public int $end = 0;
    public int $file = 0;
    /** Its doc comment as written, the lines its declaration starts and ends at */
    public string $doc = '';
    public int $line = 0;
    public int $endLine = 0;

    /**
     * @param string $ctx   the file's `namespace` and `use` lines the declaration is read in
     * @param string $ns    '' or the namespace, without a trailing `\`
     * @param string $kind  class, interface, enum
     * @param string $head  the declaration up to its brace
     */
    public function __construct(
        public string $ctx,
        public string $ns,
        public string $name,
        public string $kind,
        public string $head,
        public bool $final,
        public bool $abstract,
        public bool $readonly,
    ) {
    }

    public function fqn(): string
    {
        return ($this->ns === '' ? '' : $this->ns . '\\') . $this->name;
    }
}
