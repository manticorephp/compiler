<?php

namespace Other;

/** A second library, with a private helper cloned for the same types as the first one's. */
function joined(array $xs): string
{
    return \implode("/", $xs);
}

function run(): string
{
    return joined([1, 2]) . joined(["x"]);
}
