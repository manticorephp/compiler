<?php
// LLVM: (int) of a local that holds an int or a float (+= floor()) answers the double bits.
// issue: #857
function strip(string $s): string { return trim($s); }
function lines(?string $prev, int $width): int
{
    $messageLines = explode("\n", $prev ?? '');
    $lineCount = \count($messageLines);
    $last = strip(end($messageLines) ?? '');
    if ('' === $last) { --$lineCount; }
    foreach ($messageLines as $l) {
        $len = \strlen($l);
        if ($len > $width) { $lineCount += floor($len / $width); }
    }
    return (int) $lineCount;
}
echo lines("abc\ndefghijkl\n", 4), ' ', lines('x', 4), "\n";
