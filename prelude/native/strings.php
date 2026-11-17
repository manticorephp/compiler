<?php

// Native-backend runtime in PHP: string builtins without a stdlib twin (see math.php).

/** Every occurrence of a non-empty `$needle` in `$subject` replaced by `$rep` (`str_replace`'s worker). */
function __mir_str_replace_one(string $needle, string $rep, string $subject): string
{
    $nl = \strlen($needle);
    $found = \strpos($subject, $needle);
    if ($found === false) {
        return $subject;
    }
    $out = '';
    $pos = 0;
    while ($found !== false) {
        $at = (int)$found;
        $out .= \substr($subject, $pos, $at - $pos) . $rep;
        $pos = $at + $nl;
        $found = \strpos($subject, $needle, $pos);
    }
    return $out . \substr($subject, $pos);
}
