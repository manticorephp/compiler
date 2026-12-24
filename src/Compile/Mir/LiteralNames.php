<?php

namespace Compile\Mir;

use Lexer\Token;
use Lexer\TokenKind;

/**
 * Names a program spells in string literals (`'debug_backtrace'`), read off the token stream: what the demand scan ({@see PreludeDemand}) may count.
 */
final class LiteralNames
{
    /**
     * Is the literal of tokens `$i`..`$last` only data: compared, a `case`, a `match` arm or an array key, a subscript, a part of a longer
     * string, or one of a list of names?
     * @param Token[] $toks
     */
    public static function isData(array $toks, int $i, int $last, int $n): bool
    {
        $pk = $i > 0 ? $toks[$i - 1]->kind : '';
        $nk = $last + 1 < $n ? $toks[$last + 1]->kind : '';
        foreach ([$pk, $nk] as $k) {
            if ($k === TokenKind::DoubleEquals || $k === TokenKind::TripleEquals || $k === TokenKind::NotEquals || $k === TokenKind::NotIdentical
                || $k === TokenKind::Dot) {
                return true;
            }
        }
        if ($nk === TokenKind::DoubleArrow || ($pk === TokenKind::Keyword && \strtolower($toks[$i - 1]->lexeme) === 'case')) {
            return true;
        }
        if ($pk !== TokenKind::OpenBracket && $pk !== TokenKind::Comma) {
            return false;
        }
        $o = $i - 1;
        for ($depth = 0; $o >= 0; $o--) {
            $k = $toks[$o]->kind;
            if ($k === TokenKind::CloseParen || $k === TokenKind::CloseBracket || $k === TokenKind::CloseBrace) {
                $depth++;
            } elseif (($k === TokenKind::OpenParen || $k === TokenKind::OpenBracket || $k === TokenKind::OpenBrace) && $depth-- === 0) {
                break;
            }
        }
        if ($o < 0 || ($toks[$o]->kind !== TokenKind::OpenBracket && ($o === 0 || \strtolower($toks[$o - 1]->lexeme) !== 'array'))) {
            return false;
        }
        $bk = $o > 0 ? $toks[$o - 1]->kind : '';
        if ($pk === TokenKind::OpenBracket && ($bk === TokenKind::Variable || $bk === TokenKind::Identifier || $bk === TokenKind::CloseBracket || $bk === TokenKind::CloseParen)) {
            return true;
        }
        return ($pk === TokenKind::Comma && $toks[$i - 2]->kind === TokenKind::StringLiteral)
            || ($nk === TokenKind::Comma && $last + 2 < $n && $toks[$last + 2]->kind === TokenKind::StringLiteral);
    }
}
