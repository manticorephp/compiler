<?php

namespace Compile\Native;

use Compile\Mir\Type;

/** What one shared cell helper ({@see LowerCellShare}) lowers: its kind, member, quiet flag, operand types and the function that asked for it. */
final class CellHelperSpec
{
    /** @param Type[] $args */
    public function __construct(
        /** `g` offsetGet, `x` offsetExists, `n` offsetUnset, `o` offsetSet, `r` property read, `i` isset, `u` unset, `c` count, `m` method call, `k` method lookup */
        public string $kind,
        public string $prop,
        public bool $quiet,
        public ?Type $ix,
        /** the function the helper was first wanted by: its bind flags are the helper's ({@see dynScope} made them agree) */
        public string $owner,
        public ?Type $value,
        /** a method call (`m`): the argument types and the result type of the site */
        public array $args = [],
        public ?Type $result = null,
        public int $srcArgc = -1,
        /** a method call (`m`) from a site passing fewer arguments than some class requires: a last string parameter carries the site's " in FILE on line N" */
        public bool $short = false,
        /** a property read (`r`) of a rebound closure's `$this`: the parameter is named `this` and the body lowers it as the bind's object */
        public bool $thisRecv = false,
        public bool $tab = false,
    ) {
    }
}
