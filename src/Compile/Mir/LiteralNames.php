<?php

namespace Compile\Mir;

use Lexer\Token;
use Lexer\TokenKind;

/**
 * Names a program spells in string literals, read off the token stream: `'debug_backtrace'`, `'debug_' . 'backtrace'`, `P . 'backtrace'`,
 * `K::GET . 'Trace'`. The demand scans ({@see PreludeDemand}, Native\StdlibSource) decide what a program links before ConstFold runs.
 * ponytail: a constant is known by its bare name (every value any class gives it counts) and only when its declaration is one literal.
 */
final class LiteralNames
{
    private const LIT = '\'[\\w\\\\]*\'|"\\w*"';
    /** Values one concatenation may have over constants of one name before it is given up */
    private const MAX = 16;

    /**
     * Constant name → the literal values it is declared with (`const` and `define`).
     * @param string[] $sources
     * @return array<string, string[]>
     */
    public static function consts(array $sources): array
    {
        /** @var array<string, string[]> $out */
        $out = [];
        foreach ($sources as $src) {
            foreach (['/\bconst\s+(?:\??\w+\s+)?(\w+)\s*=\s*(' . self::LIT . ')\s*[;,]/i',
                      '/\bdefine\s*\(\s*[\'"]\\\\{0,2}(\w+)[\'"]\s*,\s*(' . self::LIT . ')\s*\)/i'] as $re) {
                $ms = [];
                \preg_match_all($re, $src, $ms);
                foreach ($ms[1] as $k => $name) {
                    $v = self::value((string)$ms[2][$k]);
                    $name = (string)$name;
                    if (!isset($out[$name])) {
                        $out[$name] = [$v];
                    } elseif (!\in_array($v, $out[$name], true)) {
                        $out[$name][] = $v;
                    }
                }
            }
        }
        return $out;
    }

    private static function value(string $lexeme): string
    {
        return \str_replace('\\\\', '\\', \substr($lexeme, 1, -1));
    }

    /**
     * The values of the operand or concatenation that starts at token `$i`, `$last` := its last token; [] when it is not made of
     * word-like literals and constants of `$consts` alone.
     * @param Token[] $toks
     * @param array<string, string[]> $consts
     * @return string[]
     */
    public static function at(array $toks, int $i, int $n, array $consts, int &$last): array
    {
        if ($i > 0 && $toks[$i - 1]->kind === TokenKind::Dot) {
            return [];
        }
        /** @var string[] $vals */
        $vals = [''];
        $j = $i;
        while (true) {
            if ($j < $n && $toks[$j]->kind === TokenKind::StringLiteral) {
                if (\preg_match('/^(?:' . self::LIT . ')$/', $toks[$j]->lexeme) !== 1) {
                    return [];
                }
                $opts = [self::value($toks[$j]->lexeme)];
            } else {
                // `P`, `\P`, `N\P`, `K::P`, `self::P`, `static::P`
                while ($j + 1 < $n && ($toks[$j]->kind === TokenKind::Backslash || $toks[$j + 1]->kind === TokenKind::Backslash
                    || $toks[$j + 1]->kind === TokenKind::DoubleColon)) {
                    $j += $toks[$j]->kind === TokenKind::Backslash ? 1 : 2;
                }
                if ($j >= $n || $toks[$j]->kind !== TokenKind::Identifier || !isset($consts[$toks[$j]->lexeme])
                    || ($j + 1 < $n && $toks[$j + 1]->kind === TokenKind::OpenParen)) {
                    return [];
                }
                $opts = $consts[$toks[$j]->lexeme];
            }
            /** @var string[] $next */
            $next = [];
            foreach ($vals as $v) {
                foreach ($opts as $o) {
                    $next[] = $v . $o;
                }
            }
            if (\count($next) > self::MAX) {
                return [];
            }
            $vals = $next;
            $last = $j;
            if ($j + 1 >= $n || $toks[$j + 1]->kind !== TokenKind::Dot) {
                return $vals;
            }
            $j += 2;
        }
    }

    /** May an operand of {@see at} start at token `$i`? A constant: only one that is concatenated or a class's. @param Token[] $toks */
    public static function starts(array $toks, int $i, int $n): bool
    {
        $k = $toks[$i]->kind;
        if ($k === TokenKind::StringLiteral) {
            return true;
        }
        if ($k === TokenKind::Backslash) {
            return $i === 0 || $toks[$i - 1]->kind !== TokenKind::Identifier;
        }
        if (($k !== TokenKind::Identifier && ($k !== TokenKind::Keyword || \strtolower($toks[$i]->lexeme) !== 'static')) || $i + 1 >= $n
            || ($i > 0 && ($toks[$i - 1]->kind === TokenKind::DoubleColon || $toks[$i - 1]->kind === TokenKind::Backslash))) {
            return false;
        }
        $nk = $toks[$i + 1]->kind;
        return $nk === TokenKind::Dot || $nk === TokenKind::DoubleColon || $nk === TokenKind::Backslash;
    }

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
