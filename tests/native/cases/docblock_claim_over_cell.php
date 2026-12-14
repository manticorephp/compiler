<?php
// an inline @var that names no type, or claims string over a cell, must not refuse the local; match of an int subject against cell conditions

final class Token
{
    public function __construct(public string $v, public int $t)
    {
    }
}

final class Lexer
{
    public const A = 1;
    private Token $nullToken;

    public function __construct()
    {
        /** @var Token<int, string> $nullToken */
        $nullToken = new Token('', 0);
        $this->nullToken = $nullToken;
    }

    public function get(): Token
    {
        return $this->nullToken;
    }

    public static function run(string $s): int
    {
        /** @var Lexer::* $tokenType */
        $tokenType = (int) substr($s, 2);
        $t = new Token($s, $tokenType);
        return $t->t;
    }
}

final class In
{
    public function getArgument(string $n): mixed
    {
        return $n === 'entity' ? 'App\Entity' : null;
    }
}

function wrapper(array $params): string
{
    /** @var class-string<Lexer> $wrapperClass */
    $wrapperClass = $params['wrapperClass'] ?? Lexer::class;
    if (!is_a($wrapperClass, Lexer::class, true)) {
        throw new \Exception('x');
    }
    return $wrapperClass;
}

function entity(object $input): string
{
    /** @var class-string|null $entityName */
    $entityName = $input->getArgument('entity');
    return $entityName ?? 'none';
}

function idna(string $d): string
{
    return match (1) {
        preg_match('/^xn--/', $d) => 'ascii',
        default => 'unicode',
    };
}

function mixedConst(int $k): mixed
{
    return $k === 7 ? 3 : 4;
}

function opt(int $option): string
{
    return match ($option) {
        mixedConst(7) => 'three',
        mixedConst(8) => 'four',
        default => 'other',
    };
}

echo (new Lexer())->get()->t, "\n";
echo Lexer::run('abc9'), "\n";
echo wrapper([]), ' ', wrapper(['wrapperClass' => 'Lexer']), "\n";
echo entity(new In()), "\n";
echo idna('xn--a'), ' ', idna('b'), "\n";
echo opt(3), ' ', opt(4), ' ', opt(5), "\n";
