<?php
// A string local the front end narrows to an object under instanceof (a branch that never runs) compiles (symfony AbstractUnicodeString::ascii).
function apply(string $s, array $rules): string
{
    while ($s !== '' && ($rules !== [])) {
        if (!$rule = array_shift($rules)) { $rules = []; }
        if ($rule instanceof \Transliterator) {
            $s = $rule->transliterate($s);
        } elseif ($rule instanceof \Closure) {
            $s = $rule($s);
        } elseif ($rule) {
            if ('up' === $rule = strtolower($rule)) { $s = strtoupper($s); }
            elseif ('rev' === $rule) { $s = strrev($s); }
        } else {
            break;
        }
    }
    return $s;
}
echo apply('abc', ['UP', 'rev']), "\n";
