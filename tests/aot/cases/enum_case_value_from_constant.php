<?php
namespace App;

const BASE = 100;
\define('OFFSET', 7);

interface HasLimit { const LIMIT = 50; }
trait Marked { const MARK = 'm'; }
final class Codes { const FIRST = 1; const PREFIX = 'x-'; const NEXT = self::FIRST + 1; }

enum Color: int
{
    const N = 4;
    case B = self::N;
    case C = Color::N + 1;
    case Neg = -1;
}

enum Source: int implements HasLimit
{
    case Inherited = self::LIMIT;
    case Foreign = Codes::NEXT;
    case Global = BASE;
    case Defined = \OFFSET;
    case Builtin = \E_USER_ERROR;
}

enum Flag: int
{
    private const BIT = 3;
    case Read = 1 << 0;
    case Write = 1 << self::BIT;
    case Both = 1 | 1 << self::BIT;
    case Masked = (~0 & 0xF0) ^ 0x10;
    case High = 1024 >> 2;
}

enum Label: string
{
    use Marked;
    const HOST = Codes::PREFIX . 'host';
    case Host = self::HOST;
    case Port = Codes::PREFIX . 'port';
    case Mark = self::MARK;
    case Name = Codes::class;
    case Plain = 'plain';
}

foreach (Color::cases() as $case) { echo $case->name, '=', $case->value, "\n"; }
foreach (Source::cases() as $case) { echo $case->name, '=', $case->value, "\n"; }
foreach (Flag::cases() as $case) { echo $case->name, '=', $case->value, "\n"; }
foreach (Label::cases() as $case) { echo $case->name, '=', $case->value, "\n"; }
echo Color::B->value, ' ', Color::from(5)->name, ' ', Flag::from(9)->name, "\n";
echo Label::from('x-host')->name, ' ', Label::tryFrom('App\Codes')?->name, ' ', \var_export(Label::tryFrom('HOST'), true), "\n";
echo \json_encode([Flag::Write, Label::Port]), "\n";
