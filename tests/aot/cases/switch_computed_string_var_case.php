<?php
// A switch on a computed string with a non-literal case compares loosely, the subject evaluated once (symfony Yaml Parser::lexInlineQuotedString).
function lex(string $s, int $cursor = 0): string
{
    $quotation = $s[$cursor];
    $line = '';
    ++$cursor;
    for (; \strlen($s) > $cursor; ++$cursor) {
        switch ($s[$cursor]) {
            case '\\':
                $line .= '\\' . ($s[++$cursor] ?? '');
                break;
            case $quotation:
                return $quotation . $line . $quotation;
            default:
                $line .= $s[$cursor];
        }
    }
    return '?' . $line;
}
echo lex('"ab\\"c" tail'), ' ', lex("'x y'"), ' ', lex('"open'), "\n";
