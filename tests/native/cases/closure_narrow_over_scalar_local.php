<?php
/** @param string[]|\Closure[] $rules */
function run(string $s, array $rules): string {
    while ($rules !== []) {
        if (!$rule = array_shift($rules)) {
            $rules = [];
        }
        if ($rule instanceof \Closure) {
            $s = $rule($s);
        } elseif ($rule) {
            $s = strtoupper($s) . $rule;
        }
    }
    return $s;
}
echo run('ab', ['x', 'y']), "\n";
echo run('ab', ['x', fn (string $s): string => $s . '!', 'z']), "\n";
