<?php
final class Loc { public function __construct(public string $f) {} }
/** @param string[] $xs */
function keep(array $xs): string { return \implode(',', \array_filter($xs, fn(string $s): bool => $s !== 'b')); }
/** @param string[] $xs */
function keys(array $xs): string { return \implode(',', \array_keys(\array_filter($xs, fn(string $k): bool => $k !== '1', ARRAY_FILTER_USE_KEY))); }
/** @param Loc[] $ls */
function locs(array $ls): int { return \count(\array_filter($ls, fn(Loc $l): bool => $l->f !== '')); }
echo keep(['a', 'b', 'c']), ' ', keys(['x', 'y', 'z']), ' ', locs([new Loc('a'), new Loc('')]), "\n";
