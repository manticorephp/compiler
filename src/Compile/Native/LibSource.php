<?php

namespace Compile\Native;

use Lexer\Lexer;
use Lexer\Token;
use Lexer\TokenKind;

/**
 * The classes of a native library, read off its source: what its `.sig` publishes of them is their declaration, every
 * method body replaced by a call of the compiled one ({@see declaration}); no body is published. The program linking the
 * library compiles that declaration as a class of its own, so layouts, descriptors, defaults, constants, static properties
 * and enum cases need no second encoding.
 */
final class LibSource
{
    /** @var LibClass[] */
    public array $classes = [];
    /** @var LibClass[] the functions, conditional ones apart */
    public array $functions = [];
    /** @var string[] the sources, `static` taken out of the classes' methods ({@see rebind}) */
    public array $sources = [];
    /** @var array<string, bool> `C::p` of every `static::$p` in class C */
    public array $lateProps = [];

    private string $src = '';
    /** @var Token[] */
    private array $t = [];
    /** @var int[] */
    private array $lines = [];
    private string $path = '';
    /** @var array<int, Token[]> */
    private array $toks = [];
    /** @var array<int, int[]> */
    private array $starts = [];
    /** @var array<int, array{0: int, 1: int, 2: string}[]> file → replacements: offset, length, text */
    private array $edits = [];
    private int $nAdded = 0;
    /** @var array<int, array<int, int>> file → the `::` of a `$x::C` → where `$x` starts */
    private array $consts = [];
    /** @var array{0: int, 1: string, 2: string}[] the current file's namespaces: the token each starts to apply at, its name, its context */
    private array $spaces = [];

    /**
     * @param string[] $sources
     * @param string[] $paths
     * @param array<string, array<int, bool>> $nested {@see NativeLib::$nested}
     */
    public function __construct(array $sources, private array $paths, array $nested = [])
    {
        $this->sources = $sources;
        foreach ($sources as $i => $s) {
            $this->src = $s;
            $this->path = $paths[$i] ?? '';
            try {
                $this->t = (new Lexer())->scan($s);
            } catch (\Throwable $e) {
                // (the parser reports it)
                continue;
            }
            $this->lines = [0];
            $at = \strpos($s, "\n");
            while ($at !== false) {
                $this->lines[] = $at + 1;
                $at = \strpos($s, "\n", $at + 1);
            }
            $this->toks[$i] = $this->t;
            $this->starts[$i] = $this->lines;
            foreach ($this->t as $k => $tok) {
                if ($tok->kind === TokenKind::DoubleColon && $this->word($k + 1) !== 'class') {
                    $this->dynamic($i, $k);
                }
            }
            $n = \count($this->classes);
            $nf = \count($this->functions);
            $this->file();
            if ($nested !== []) {
                $this->nested($nested);
            }            for (; $n < \count($this->classes); $n++) {
                $this->classes[$n]->file = $i;
                foreach ($this->classes[$n]->members as $m) {
                    $m->file = $i;
                }
            }
            for (; $nf < \count($this->functions); $nf++) {
                $this->functions[$nf]->file = $i;
            }
        }
        $this->rebind();
        $this->t = [];
        $this->toks = [];
        $this->starts = [];
        $this->edits = [];
        $this->src = '';
    }

    public function path(int $file): string
    {
        $p = $this->paths[$file] ?? '';
        return $p === '' ? '' : \Manticore\__mc_abs_source_path($p);
    }

    private function open(int $file): void
    {
        $this->t = $this->toks[$file];
        $this->lines = $this->starts[$file];
        $this->src = $this->sources[$file];
    }

    // ── late static binding ───────────────────────────────────────────

    /** What {@see rebind} calls the methods it adds */
    public const ADDED = '__mclsb_';

    /**
     * The called class is one the program knows, so what names it runs there: each `new static(…)`, `static::m(…)` and
     * `static::C` of a library's method becomes a call of a method added to its class, whose body is that expression and is
     * published with the class's declaration. A static method learns its called class from the one the program compiled for it
     * ({@see declaration}, `__mc_lsb`); a call `self::` / `parent::` of a method that asks passes the called class on, as php
     * does. In a class nothing extends `static` is `self`.
     */
    private function rebind(): void
    {
        /** @var array<string, bool> $late the static methods that ask, by name */
        $late = [];
        do {
            $more = false;
            foreach ($this->classes as $c) {
                foreach ($c->members as $m) {
                    if ($m->kind !== 'method' || $m->bare || $m->lateBound || $c->final) {
                        continue;
                    }
                    $this->open($m->file);
                    if ($this->asks($m, $late)) {
                        $m->lateBound = true;
                        if ($m->static) {
                            $late[\strtolower($m->name)] = true;
                            $more = true;
                        }
                    }
                }
            }
        } while ($more);
        foreach ($this->classes as $c) {
            if ($c->kind === 'trait') {
                continue;
            }
            foreach ($c->members as $m) {
                if ($m->kind === 'method' && !$m->bare) {
                    $this->open($m->file);
                    $this->rebindMethod($c, $m, $late);
                }
            }
            if ($c->added !== '') {
                $this->open($c->file);
                $this->edits[$c->file][] = [$this->offset($c->end), 0, \str_replace("\n", ' ', $c->added)];
            }
        }
        foreach ($this->consts as $file => $sites) {
            $this->open($file);
            foreach ($sites as $k => $from) {
                // (in no method: nothing private is seen there)
                $this->edits[$file][] = [$this->offset($from), 0, '\\constant((\\is_object($__mco = '];
                $this->replace($file, $k, $k + 1, ') ? \\get_class($__mco) : $__mco) . \'::' . $this->t[$k + 1]->lexeme . '\')');
            }
        }
        foreach ($this->edits as $file => $edits) {
            \usort($edits, static fn(array $a, array $b): int => $b[0] <=> $a[0] ?: $b[1] <=> $a[1]);
            $s = $this->sources[$file];
            foreach ($edits as [$at, $len, $to]) {
                $s = \substr($s, 0, $at) . $to . \str_repeat("\n", \substr_count(\substr($s, $at, $len), "\n")) . \substr($s, $at + $len);
            }
            $this->sources[$file] = $s;
        }
    }

    /**
     * `$x::m()` / `$x::C` at the `::` of token `$k`: the front end would answer them by a chain over the classes it knows,
     * which here are not all (`$x::$p` the front end hands the program as it is). Written as the callable `[$x, 'm' . '']` (a literal name would be answered by that chain) and as `constant()`, which the program answers.
     */
    private function dynamic(int $file, int $k): void
    {
        $from = $this->start($k - 1);
        if ($from < 0) {
            return;
        }
        $named = $this->kind($k + 1) === TokenKind::Variable;
        $call = $this->kind($k + 2) === TokenKind::OpenParen;
        if ($this->kind($k + 1) === TokenKind::OpenBrace) {
            $end = $this->close($k + 1) - 1;
            if ($this->kind($end + 1) === TokenKind::OpenParen) {
                $this->edits[$file][] = [$this->offset($from), 0, '['];
                $this->replace($file, $k, $k + 1, ', (');
                $this->replace($file, $end, $end, ') . \'\']');
            }
        } elseif (($named || $this->word($k + 1) !== '') && $call) {
            $this->edits[$file][] = [$this->offset($from), 0, '['];
            $this->replace($file, $k, $k + 1, ', ' . ($named ? $this->t[$k + 1]->lexeme : "'" . $this->t[$k + 1]->lexeme . "' . ''") . ']');
        } elseif (!$named && $this->word($k + 1) !== '') {
            $this->consts[$file][$k] = $from;
        }
    }

    /** The first token of the expression that ends at token `$i`, -1 when that is a class name or a keyword. */
    private function start(int $i): int
    {
        $k = $this->kind($i);
        if ($k === TokenKind::CloseParen || $k === TokenKind::CloseBracket) {
            for ($d = 0; $i >= 0; $i--) {
                $b = $this->kind($i);
                $d += $b === TokenKind::CloseParen || $b === TokenKind::CloseBracket ? 1
                    : ($b === TokenKind::OpenParen || $b === TokenKind::OpenBracket ? -1 : 0);
                if ($d === 0) {
                    break;
                }
            }
            $p = $this->kind($i - 1);
            return $p === TokenKind::Variable || $p === TokenKind::Identifier || $p === TokenKind::CloseParen
                || $p === TokenKind::CloseBracket ? $this->start($i - 1) : $i;
        }
        $p = $this->kind($i - 1);
        if ($p === TokenKind::Arrow || $p === TokenKind::NullsafeArrow || ($p === TokenKind::DoubleColon && $k === TokenKind::Variable)) {
            $at = $this->start($i - 2);
            return $at < 0 ? $i - 2 : $at;
        }
        return $k === TokenKind::Variable ? $i : -1;
    }

    /** `static::`, `self::`, `parent::` at token `$i`, '' for anything else. */
    private function scope(int $i): string
    {
        $w = $this->word($i);
        return ($w === 'static' || $w === 'self' || $w === 'parent') && $this->kind($i + 1) === TokenKind::DoubleColon ? $w : '';
    }

    /** `constant(` / `defined(` at token `$i`, of a name that may begin with `static::`. */
    private function asksConst(int $i): bool
    {
        $w = \ltrim($this->word($i), '\\');
        if (($w !== 'constant' && $w !== 'defined') || $this->kind($i + 1) !== TokenKind::OpenParen || $this->kind($i + 2) === TokenKind::Ellipsis) {
            return false;
        }
        $p = $this->kind($i - 1);
        if ($p === TokenKind::Arrow || $p === TokenKind::NullsafeArrow || $p === TokenKind::DoubleColon || $this->word($i - 1) === 'function' || $this->word($i - 1) === 'new') {
            return false;
        }
        return $this->kind($i + 2) !== TokenKind::StringLiteral
            || \str_starts_with(\strtolower(\ltrim($this->t[$i + 2]->lexeme, '\'"\\')), 'static::');
    }

    /** @param array<string, bool> $late */
    private function asks(LibMember $m, array $late): bool
    {
        for ($i = $m->from; $i < $m->to; $i++) {
            $w = \ltrim($this->word($i), '\\');
            if ($this->asksConst($i) || $w === 'get_called_class' || $w === 'forward_static_call' || $w === 'forward_static_call_array' || ($w === 'static' && ($this->word($i - 1) === 'new' || $this->word($i - 1) === 'instanceof'))) {
                return true;
            }
            $s = $this->scope($i);
            if (($s === 'static' && ($this->kind($i + 2) !== TokenKind::Variable || $this->kind($i + 3) === TokenKind::OpenParen))
                || ($s !== '' && isset($late[$this->word($i + 2)]) && $this->kind($i + 3) === TokenKind::OpenParen)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, bool> $late */
    private function rebindMethod(LibClass $c, LibMember $m, array $late): void
    {
        $at = $c->fqn() . '::' . $m->name . '()';
        /** @var array{0: int, 1: bool}[] $in the closures around the token: where each ends, whether it has a `$this` */
        $in = [];
        /** @var int[] $closures where each takes one more captured variable */
        $closures = [];
        $needs = false;
        for ($i = $m->from + 1; $i < $m->to - 1; $i++) {
            while ($in !== [] && $i >= $in[\count($in) - 1][0]) {
                \array_pop($in);
            }
            $this_ = $in === [] ? !$m->static : $in[\count($in) - 1][1];
            $w = \ltrim($this->word($i), '\\');
            $prev = $this->kind($i - 1);
            $from = $this->consts[$m->file][$i] ?? -1;
            if ($from >= 0) {
                // (by a method of this class, which sees its private constants)
                $name = self::ADDED . (string)$this->nAdded++;
                $c->added .= 'final protected static function ' . $name . '(mixed $a): mixed { return $a::' . $this->t[$i + 1]->lexeme . "; }\n";
                $this->edits[$m->file][] = [$this->offset($from), 0, 'self::' . $name . '('];
                $this->replace($m->file, $i, $i + 1, ')');
                unset($this->consts[$m->file][$i]);
                continue;
            }
            if ($prev === TokenKind::Arrow || $prev === TokenKind::NullsafeArrow || $prev === TokenKind::DoubleColon) {
                continue;
            }
            if ($w === 'function' || $w === 'fn') {
                $p = $this->kind($i + 1) === TokenKind::Ampersand ? $i + 2 : $i + 1;
                if ($this->kind($p) !== TokenKind::OpenParen) {
                    continue;
                }
                $has = $this_ && $this->word($i - 1) !== 'static';
                $e = $this->close($p);
                if ($w === 'fn') {
                    while ($this->kind($e) !== TokenKind::DoubleArrow && $this->kind($e) !== TokenKind::Eof) {
                        $e++;
                    }
                    $in[] = [$this->until($e + 1, true), $has];
                    continue;
                }
                $closures[] = $this->word($e) === 'use' ? $e + 1 : -$e;
                while ($this->kind($e) !== TokenKind::OpenBrace && $this->kind($e) !== TokenKind::Eof) {
                    $e++;
                }
                $in[] = [$this->close($e), $has];
                continue;
            }
            $class = $this_ ? '$this::class' : '$__mcls';
            if (($w === 'forward_static_call' || $w === 'forward_static_call_array') && !$c->final && $this->kind($i + 1) === TokenKind::OpenParen) {
                // (by a method of this class the program compiles, where the called class is)
                $end = $this->until($i + 2, true);
                $literal = $this->kind($i + 2) === TokenKind::OpenBracket || $this->kind($i + 2) === TokenKind::StringLiteral;
                for ($k = $i + 2; $k < $end; $k++) {
                    $literal = $literal && $this->kind($k) !== TokenKind::Variable;
                }
                $call = $this->add($c, $at, '\\' . $w, 'mixed', $i + 1, $this_, $literal ? $this->text($i + 2, $end) : '');
                $last = !$literal ? $i + 1 : ($this->kind($end) === TokenKind::Comma ? $end : $end - 1);
                $this->replace($m->file, $prev === TokenKind::Backslash ? $i - 1 : $i, $last, $call);
                $needs = $needs || !$this_;
                continue;
            }
            if (!$c->final && $this->asksConst($i)) {
                // (the called class, for a name that begins with `static::`)
                $end = $this->close($i + 1) - 1;
                $this->edits[$m->file][] = [$this->offset($end), 0, ($this->kind($end - 1) === TokenKind::Comma ? ' ' : ', ') . $class];
                $needs = $needs || !$this_;
                continue;
            }
            if ($w === 'get_called_class' && $this->kind($i + 1) === TokenKind::OpenParen) {
                $this->replace($m->file, $prev === TokenKind::Backslash ? $i - 1 : $i, $i + 2, $c->final ? 'self::class' : $class);
                $needs = $needs || !$this_;
                continue;
            }
            if ($w === 'static' && ($this->word($i - 1) === 'new' || $this->word($i - 1) === 'instanceof') && $this->kind($i + 1) !== TokenKind::DoubleColon) {
                if ($c->final) {
                    $this->replace($m->file, $i, $i, 'self');
                } elseif ($this->word($i - 1) === 'instanceof') {
                    $this->replace($m->file, $i, $i, '(' . $class . ')');
                } else {
                    $open = $this->kind($i + 1) === TokenKind::OpenParen ? $i + 1 : -1;
                    $this->replace($m->file, $i - 1, $open < 0 ? $i : $open, $this->add($c, $at, 'new static', '\\' . $c->fqn(), $open, $this_));
                }
                $needs = $needs || !$this_;
                continue;
            }
            $s = $this->scope($i);
            $name = $this->word($i + 2);
            if ($s === '' || ($s !== 'static' && !isset($late[$name])) || ($c->final && $s !== 'parent')) {
                if ($s === 'static') {
                    $this->replace($m->file, $i, $i, 'self');
                }
                continue;
            }
            if ($s === 'static' && $this->kind($i + 2) === TokenKind::Variable
                && ($this->kind($i + 3) !== TokenKind::OpenParen || $this->word($i - 1) === 'new')) {
                $this->lateProps[$c->fqn() . '::' . \substr($this->t[$i + 2]->lexeme, 1)] = true;
                $this->replace($m->file, $i, $i, 'self');
                continue;
            }
            if ($s === 'static' && $this->kind($i + 2) === TokenKind::Variable) {
                // (`static::$n()`: the method is named at run time)
                $this->replace($m->file, $i, $i + 2, '[' . ($this_ ? '$this' : $class) . ', ' . $this->t[$i + 2]->lexeme . ']');
                $needs = $needs || !$this_;
                continue;
            }
            if ($s === 'static' && $this->kind($i + 2) === TokenKind::OpenBrace) {
                $end = $this->close($i + 2) - 1;
                if ($this->kind($end + 1) === TokenKind::OpenParen) {
                    $this->replace($m->file, $i, $i + 2, '[' . ($this_ ? '$this' : $class) . ', (');
                    $this->replace($m->file, $end, $end, ') . \'\']');
                    $needs = $needs || !$this_;
                    continue;
                }
            }
            if ($name === '') {
                throw new \RuntimeException($at . ' names a member of static:: at run time: a native library cannot hold that yet');
            }
            $call = $this->kind($i + 3) === TokenKind::OpenParen;
            if ($s === 'static' && $call && $this->kind($i + 4) === TokenKind::Ellipsis && $this->kind($i + 5) === TokenKind::CloseParen) {
                // (`static::m(...)`: the closure of the class the call names at run time)
                $this->replace($m->file, $i, $i + 5, '\\Closure::fromCallable([' . ($this_ ? '$this' : ($c->final ? 'self::class' : $class)) . ', \'' . $this->t[$i + 2]->lexeme . '\'])');
                $needs = $needs || !$this_;
                continue;
            }
            if ($name === 'class' && !$call) {
                $this->replace($m->file, $i, $i + 2, $class);
            } elseif ($call) {
                $ret = '';
                foreach ($c->members as $o) {
                    $ret = $o->kind === 'method' && \strtolower($o->name) === $name ? $o->ret : $ret;
                }
                // (`m(...)`: the added method makes the closure)
                $fcc = $this->kind($i + 4) === TokenKind::Ellipsis && $this->kind($i + 5) === TokenKind::CloseParen;
                $w = $this->add($c, $at, $s . '::' . $this->t[$i + 2]->lexeme, $fcc ? '\\Closure' : $ret, $i + 3, $this_);
                if ($c->final) {
                    $this->replace($m->file, $i, $i + ($fcc ? 4 : 3), \str_replace('$__mcls', 'self::class', $w));
                    continue;
                }
                $this->replace($m->file, $i, $i + ($fcc ? 4 : 3), $w);
            } elseif ($s === 'static') {
                $this->replace($m->file, $i, $i + 2, $this->add($c, $at, 'static::' . $this->t[$i + 2]->lexeme, '', -2, $this_));
            }
            $needs = $needs || !$this_;
        }
        if (!$needs || $c->final) {
            return;
        }
        $this->edits[$m->file][] = [$this->offset($m->from) + 1, 0, ' $__mcls = ' . ($m->static ? '\\__mc_lsb()' : '$this::class') . ';'];
        foreach ($closures as $k) {
            // (`use (`, or the token after the parameters)
            $this->edits[$m->file][] = $k > 0 ? [$this->offset($k) + 1, 0, '$__mcls, '] : [$this->offset(-$k), 0, ' use ($__mcls) '];
        }
    }

    private function replace(int $file, int $from, int $to, string $with): void
    {
        $at = $this->offset($from);
        $this->edits[$file][] = [$at, $this->offset($to) + \strlen($this->t[$to]->lexeme) - $at, $with];
    }

    /**
     * A method of `$c` that evaluates `$what` with the arguments of the parenthesis at token `$open` (-1: none written, -2: `$what`
     * is no call); returns the start of a call of it, up to its parenthesis (closed when there was none).
     */
    private function add(LibClass $c, string $at, string $what, string $ret, int $open, bool $this_, string $first = ''): string
    {
        $name = self::ADDED . ($what === 'new static' ? 'new_' : '') . (string)$this->nAdded++;
        /** @var string[] $params */
        $params = [];
        /** @var string[] $pass */
        $pass = [];
        $end = $open < 0 ? 0 : $this->close($open) - 1;
        $from = $open + 1;
        if ($first !== '') {
            // (an argument the added method spells itself)
            $pass[] = $first;
            $from = $this->until($from, true) + 1;
        }
        for ($i = $from; $open >= 0 && $i < $end; $i = $this->until($i, true) + 1) {
            $v = '$a' . (string)\count($params);
            if ($this->kind($i) === TokenKind::Ellipsis && $this->until($i, true) === $i + 1) {
                $pass[] = '...';
                continue;
            }
            if ($this->kind($i) === TokenKind::Question && $this->until($i, true) === $i + 1) {
                throw new \RuntimeException($at . ' applies ' . $what . '() partially: a native library cannot hold that yet');
            }
            if ($this->kind($i) === TokenKind::Ellipsis) {
                $params[] = 'mixed ...' . $v;
                $pass[] = '...' . $v;
                continue;
            }
            $named = $this->word($i) !== '' && $this->kind($i + 1) === TokenKind::Colon;
            $v = $named ? '$' . $this->t[$i]->lexeme : $v;
            $params[] = 'mixed ' . ($this->byRef($what, $named ? $v : \count($params)) ? '&' : '') . $v;
            $pass[] = ($named ? $this->t[$i]->lexeme . ': ' : '') . $v;
        }
        $void = \in_array(\strtolower($ret), ['void', 'never'], true);
        $ret = $ret === '' ? 'mixed' : $ret;
        $run = $void ? '' : 'return ';
        $body = $run . $what . ($open === -2 ? '' : '(' . \implode(', ', $pass) . ')') . ';';
        $list = \implode(', ', $params);
        if ($this_) {
            $c->added .= 'final protected function ' . $name . '(' . $list . '): ' . $ret . ' { ' . $body . " }\n";
            return '$this->' . $name . '(' . ($open < 0 ? ')' : '');
        }
        $c->added .= 'final protected static function ' . $name . 'c(' . $list . '): ' . $ret . ' { ' . $body . " }\n"
            . 'final protected static function ' . $name . '(string $__c' . ($list === '' ? '' : ', ' . $list) . '): ' . $ret . ' { ' . $run . '$__c::' . $name . 'c(' . \implode(', ', \array_diff($pass, ['...', $first])) . "); }\n";
        return 'self::' . $name . '($__mcls' . ($open < 0 ? ')' : ($params === [] ? '' : ', '));
    }

    /** Does a class of the library declare parameter `$k` of what `$what` (`static::m`) calls by reference? */
    private function byRef(string $what, int|string $k): bool
    {
        $m = \str_contains($what, '::') ? \strtolower(\substr($what, (int)\strpos($what, '::') + 2)) : '__construct';
        foreach ($this->classes as $c) {
            foreach ($c->members as $o) {
                if ($o->kind === 'method' && \strtolower($o->name) === $m
                    && (\is_int($k) ? \str_starts_with($o->args[$k] ?? '', '&') : \in_array('&' . $k, $o->args, true))) {
                    return true;
                }
            }
        }
        return false;
    }

    /** What it declares: `f:` functions, `c:` classes, in lower case. @return array<string, bool> */
    public function units(): array
    {
        $out = [];
        foreach ($this->functions as $f) {
            $out['f:' . \strtolower($f->fqn())] = true;
        }
        foreach ($this->classes as $c) {
            $out['c:' . \strtolower($c->fqn())] = true;
        }
        return $out;
    }

    // ── the declarations ──────────────────────────────────────────────

    private function kind(int $i): string
    {
        return isset($this->t[$i]) ? $this->t[$i]->kind : TokenKind::Eof;
    }

    /** Token `$i` as a lowercased keyword or name, '' for anything else. */
    private function word(int $i): string
    {
        $k = $this->kind($i);
        return $k === TokenKind::Keyword || $k === TokenKind::Identifier ? \strtolower($this->t[$i]->lexeme) : '';
    }

    private function offset(int $i): int
    {
        return $this->lines[$this->t[$i]->line - 1] + $this->t[$i]->column - 1;
    }

    /** Tokens `$from` to `$to` (exclusive) as source on as many lines, without comments, `__FILE__` and its like as their values. */
    private function text(int $from, int $to): string
    {
        $out = '';
        $end = -1;
        $line = 0;
        for ($i = $from; $i < $to; $i++) {
            $t = $this->t[$i];
            if ($t->kind === TokenKind::DocComment) {
                continue;
            }
            $at = $this->offset($i);
            $lex = $t->lexeme;
            if ($end >= 0 && $at > $end) {
                $out .= $t->line > $line ? \str_repeat("\n", $t->line - $line) : ' ';
            }
            $end = $at + \strlen($lex);
            $line = $t->line + \substr_count($lex, "\n");
            if ($t->kind === TokenKind::MagicConstant) {
                $m = \strtoupper($lex);
                if ($m === '__FILE__' || $m === '__DIR__') {
                    $p = \Manticore\__mc_abs_source_path($this->path);
                    $lex = "'" . \str_replace(['\\', "'"], ['\\\\', "\\'"], $m === '__FILE__' ? $p : \dirname($p)) . "'";
                } elseif ($m === '__LINE__') {
                    $lex = (string)$t->line;
                }
            }
            $out .= $lex;
        }
        return $out;
    }

    /** The token after the bracket that closes the one at `$i`. */
    private function close(int $i): int
    {
        $d = 0;
        $n = \count($this->t);
        for (; $i < $n; $i++) {
            $k = $this->t[$i]->kind;
            if ($k === TokenKind::OpenBrace || $k === TokenKind::OpenParen || $k === TokenKind::OpenBracket || $k === TokenKind::AttributeStart) {
                $d++;
            } elseif ($k === TokenKind::CloseBrace || $k === TokenKind::CloseParen || $k === TokenKind::CloseBracket) {
                $d--;
                if ($d === 0) {
                    return $i + 1;
                }
            }
        }
        return $n;
    }

    private function opens(int $i): bool
    {
        $k = $this->kind($i);
        return $k === TokenKind::OpenBrace || $k === TokenKind::OpenParen || $k === TokenKind::OpenBracket || $k === TokenKind::AttributeStart;
    }

    private function file(): void
    {
        $ns = '';
        $uses = '';
        $n = \count($this->t);
        $start = 0;
        $this->spaces = [[0, '', '']];
        for ($i = 0; $i < $n;) {
            $w = $this->word($i);
            $k = $this->kind($i);
            if ($w === 'namespace') {
                $j = $i + 1;
                while ($j < $n && $this->kind($j) !== TokenKind::Semicolon && $this->kind($j) !== TokenKind::OpenBrace) {
                    $j++;
                }
                $ns = \trim($this->text($i + 1, $j));
                $uses = '';
                $i = $j + 1;
                $start = $i;
                $this->spaces[] = [$i, $ns, 'namespace ' . $ns . ";\n"];
            } elseif ($w === 'use') {
                $j = $i;
                while ($j < $n && $this->kind($j) !== TokenKind::Semicolon) {
                    $j++;
                }
                $uses .= $this->text($i, $j + 1) . "\n";
                $i = $j + 1;
                $start = $i;
                $this->spaces[] = [$i, $ns, ($ns === '' ? '' : 'namespace ' . $ns . ";\n") . $uses];
            } elseif (($w === 'class' || $w === 'interface' || $w === 'enum' || $w === 'trait') && $this->kind($i + 1) !== TokenKind::DoubleColon
                && $this->word($i + 1) !== '' && $this->declares($start, $i)) {
                $i = $this->type($start, $i, $w, ($ns === '' ? '' : 'namespace ' . $ns . ";\n") . $uses, $ns);
                $start = $i;
            } elseif ($w === 'function' && $this->declares($start, $i) && $this->kind($this->kind($i + 1) === TokenKind::Ampersand ? $i + 2 : $i + 1) !== TokenKind::OpenParen) {
                $i = $this->func($start, $i, ($ns === '' ? '' : 'namespace ' . $ns . ";\n") . $uses, $ns);
                $start = $i;
            } elseif ($this->opens($i)) {
                $attr = $k === TokenKind::AttributeStart;
                $brace = $k === TokenKind::OpenBrace;
                $i = $this->close($i);
                if ($brace) {
                    $start = $i;
                } elseif ($attr) {
                    // (belongs to the declaration after it)
                    continue;
                }
            } else {
                $i++;
                if ($k === TokenKind::Semicolon || $k === TokenKind::CloseBrace || $k === TokenKind::OpenTag || $k === TokenKind::CloseTag || $k === TokenKind::InlineHtml) {
                    $start = $i;
                }
            }
        }
    }

    private function func(int $start, int $at, string $ctx, string $ns): int
    {
        $f = new LibClass($ctx, $ns, '', 'function', '', true, false, false);
        $i = $this->method($f, $at, $this->text($start, $at), 'public', true, true);
        $m = $f->members[0];
        $f->name = $m->name;
        $m->doc = $this->doc($start, $at);
        $m->line = $this->t[$this->first($start)]->line;
        $m->endLine = $this->t[$i - 1]->line;
        $m->body = $m->bare || !\str_contains($m->mods, '#[') ? '' : $this->text($m->from, $m->to);
        $this->functions[] = $f;
        return $i;
    }

    /**
     * The declarations inside blocks and bodies {@see file} passed over, those the front end says are live: published as the
     * top-level ones are, which is where the program has them.
     *
     * @param array<string, array<int, bool>> $live
     */
    private function nested(array $live): void
    {
        $path = \Manticore\__mc_abs_source_path($this->path);
        $n = \count($this->t);
        $space = 0;
        for ($i = 0; $i < $n; $i++) {
            while (isset($this->spaces[$space + 1]) && $this->spaces[$space + 1][0] <= $i) {
                $space++;
            }
            $w = $this->word($i);
            $fn = $w === 'function';
            if (!$fn && $w !== 'class' && $w !== 'interface' && $w !== 'enum') {
                continue;
            }
            $at = $fn && $this->kind($i + 1) === TokenKind::Ampersand ? $i + 2 : $i + 1;
            if ($this->word($at) === '') {
                continue;
            }
            [, $ns, $ctx] = $this->spaces[$space];
            $lines = $live[$path . "\t" . \strtolower(($ns === '' ? '' : $ns . '\\') . $this->t[$at]->lexeme)] ?? [];
            $start = $i;
            while ($start > 0 && !\in_array($this->kind($start - 1), [TokenKind::Semicolon, TokenKind::OpenBrace, TokenKind::CloseBrace, TokenKind::OpenTag], true)) {
                $start--;
            }
            for ($line = $this->t[$this->first($start)]->line; $line <= $this->t[$at]->line; $line++) {
                if (isset($lines[$line]) && ($fn || $this->declares($start, $i))) {
                    if ($fn) {
                        $this->func($start, $i, $ctx, $ns);
                    } else {
                        $this->type($start, $i, $w, $ctx, $ns);
                        $this->classes[\count($this->classes) - 1]->nested = true;
                    }                    break;
                }
            }
        }
    }

    /** The last doc comment among tokens `$from` to `$to`. */
    private function doc(int $from, int $to): string
    {
        $d = '';
        for ($i = $from; $i < $to; $i++) {
            $d = $this->kind($i) === TokenKind::DocComment ? $this->t[$i]->lexeme : $d;
        }
        return $d;
    }

    /** The first token from `$i` on that is no doc comment. */
    private function first(int $i): int
    {
        while ($this->kind($i) === TokenKind::DocComment) {
            $i++;
        }
        return $i;
    }

    /** Only attributes and class modifiers stand between `$from` and `$to`. */
    private function declares(int $from, int $to): bool
    {
        for ($i = $from; $i < $to;) {
            if ($this->kind($i) === TokenKind::AttributeStart) {
                $i = $this->close($i);
                continue;
            }
            if ($this->kind($i) !== TokenKind::DocComment && !\in_array($this->word($i), ['final', 'abstract', 'readonly'], true)) {
                return false;
            }
            $i++;
        }
        return true;
    }

    private function type(int $from, int $at, string $kind, string $ctx, string $ns): int
    {
        /** @var array<string, bool> $mods */
        $mods = [];
        for ($i = $from; $i < $at; $i++) {
            $mods[$this->word($i)] = true;
        }
        $open = $at;
        while ($this->kind($open) !== TokenKind::OpenBrace && $this->kind($open) !== TokenKind::Eof) {
            $open++;
        }
        $c = new LibClass($ctx, $ns, $this->t[$at + 1]->lexeme, $kind, $this->text($from, $open),
            isset($mods['final']) || $kind === 'enum', isset($mods['abstract']) || $kind === 'interface', isset($mods['readonly']));
        $c->doc = $this->doc($from, $at);
        $c->line = $this->t[$this->first($from)]->line;
        $this->classes[] = $c;
        $i = $open + 1;
        $n = \count($this->t);
        while ($i < $n && $this->kind($i) !== TokenKind::CloseBrace) {
            $k = \count($c->members);
            $from = $i;
            $i = $this->member($c, $i);
            for (; $k < \count($c->members); $k++) {
                $m = $c->members[$k];
                if ($m->promoted === '') {
                    $m->doc = $this->doc($from, $m->kind === 'method' && !$m->bare ? $m->from : $i);
                    $m->line = $this->t[$this->first($from)]->line;
                    $m->endLine = $this->t[$i - 1]->line;
                }
            }
        }
        $c->end = $i;
        $c->endLine = $i < $n ? $this->t[$i]->line : 0;
        return $i + 1;
    }

    private function member(LibClass $c, int $i): int
    {
        $start = $i;
        $vis = 'public';
        $static = false;
        $final = false;
        $readonly = $c->readonly;
        while (true) {
            $w = $this->word($i);
            if ($this->kind($i) === TokenKind::DocComment) {
                $i++;
            } elseif ($this->kind($i) === TokenKind::AttributeStart) {
                $i = $this->close($i);
            } elseif ($w === 'public' || $w === 'protected' || $w === 'private') {
                if ($this->kind($i + 1) === TokenKind::OpenParen) {
                    // `private(set)`
                    $i = $this->close($i + 1);
                } else {
                    $vis = $w;
                    $i++;
                }
            } elseif ($w === 'static') {
                $static = true;
                $i++;
            } elseif ($w === 'final' || $w === 'abstract' || $w === 'readonly' || $w === 'var') {
                $final = $final || $w === 'final';
                $readonly = $readonly || $w === 'readonly';
                $i++;
            } else {
                break;
            }
        }
        $mods = $this->text($start, $i);
        $w = $this->word($i);
        if ($w === 'use') {
            $c->traits = true;
            while ($this->kind($i) !== TokenKind::Semicolon && $this->kind($i) !== TokenKind::OpenBrace && $this->kind($i) !== TokenKind::Eof) {
                $i++;
            }
            return $this->kind($i) === TokenKind::OpenBrace ? $this->close($i) : $i + 1;
        }
        if ($w === 'const' || $w === 'case') {
            $j = $this->until($i, false);
            $c->members[] = new LibMember($w, $this->word($i + 1), $mods, $this->text($i, $j), $vis);
            return $j + 1;
        }
        if ($w === 'function') {
            return $this->method($c, $i, $mods, $vis, $static, $final);
        }
        // properties: `int $a = 1, $b;`
        $j = $i;
        while ($this->kind($j) !== TokenKind::Variable && $this->kind($j) !== TokenKind::Eof) {
            $j++;
        }
        $type = $this->text($i, $j);
        while ($this->kind($j) === TokenKind::Variable) {
            $p = new LibMember('prop', \substr($this->t[$j]->lexeme, 1), $mods, $type, $vis, $static, $final, $readonly);
            $c->members[] = $p;
            $j++;
            if ($this->kind($j) === TokenKind::Equals) {
                $e = $this->until($j, true);
                $p->default = $this->text($j + 1, $e);
                $j = $e;
            }
            if ($this->kind($j) === TokenKind::OpenBrace) {
                throw new \RuntimeException('property ' . $c->fqn() . '::$' . $p->name . ' has hooks: a native library cannot hold one yet');
            }
            $j++;
            while ($this->kind($j) === TokenKind::DocComment && $this->kind($j + 1) === TokenKind::Variable) {
                $j++;
            }
        }
        return \max($j, $i + 1);
    }

    /** The `;` (or `,` when `$comma`) that ends the expression from `$i` at this level, or the bracket closing around it. */
    private function until(int $i, bool $comma): int
    {
        while (true) {
            $k = $this->kind($i);
            if ($k === TokenKind::Semicolon || $k === TokenKind::Eof || ($comma && $k === TokenKind::Comma)
                || $k === TokenKind::CloseParen || $k === TokenKind::CloseBracket || $k === TokenKind::CloseBrace) {
                return $i;
            }
            $i = $this->opens($i) ? $this->close($i) : $i + 1;
        }
    }

    private function method(LibClass $c, int $i, string $mods, string $vis, bool $static, bool $final): int
    {
        $i++;
        $amp = $this->kind($i) === TokenKind::Ampersand;
        if ($amp) {
            $i++;
        }
        $m = new LibMember('method', $this->t[$i]->lexeme, $mods, $amp ? '&' : '', $vis, $static, $final);
        $open = $i + 1;
        if ($this->kind($open) !== TokenKind::OpenParen) {
            throw new \RuntimeException('function ' . ($c->name === '' ? '' : $c->fqn() . '::') . $m->name . '() is generic: a native library cannot hold one');
        }
        $end = $this->close($open) - 1;
        for ($j = $open + 1; $j < $end; $j++) {
            $j = $this->param($c, $m, $j);
        }
        $i = $end + 1;
        if ($this->kind($i) === TokenKind::Colon) {
            $j = $i + 1;
            while ($this->kind($j) !== TokenKind::Semicolon && $this->kind($j) !== TokenKind::OpenBrace && $this->kind($j) !== TokenKind::Eof) {
                $j++;
            }
            $m->ret = $this->text($i + 1, $j);
            $i = $j;
        }
        $c->members[] = $m;
        if ($this->kind($i) !== TokenKind::OpenBrace) {
            $m->bare = true;
            return $i + 1;
        }
        $m->from = $i;
        $m->to = $this->close($i);
        return $m->to;
    }

    /** The parameter at `$i`, added to `$m`; a promoted one's property to `$c`. Returns the token that ends it. */
    private function param(LibClass $c, LibMember $m, int $i): int
    {
        $attr = $i;
        while ($this->kind($i) === TokenKind::AttributeStart || $this->kind($i) === TokenKind::DocComment) {
            $i = $this->kind($i) === TokenKind::DocComment ? $i + 1 : $this->close($i);
        }
        $attrs = $this->text($attr, $i);
        $from = $i;
        $vis = '';
        $readonly = $c->readonly;
        while (\in_array($this->word($i), ['public', 'protected', 'private', 'readonly', 'final'], true)) {
            $w = $this->word($i);
            if ($this->kind($i + 1) === TokenKind::OpenParen) {
                $vis = $vis === '' ? 'public' : $vis;
                $i = $this->close($i + 1);
                continue;
            }
            $vis = $w === 'readonly' || $w === 'final' ? ($vis === '' ? 'public' : $vis) : $w;
            $readonly = $readonly || $w === 'readonly';
            $i++;
        }
        // (a type may hold a comma of its own, `array<int, string>`)
        $last = $this->until($i, false);
        $v = $i;
        while ($v < $last && $this->kind($v) !== TokenKind::Variable) {
            $v = $this->opens($v) ? $this->close($v) : $v + 1;
        }
        $end = $this->until($v < $last ? $v : $i, true);
        $name = $this->kind($v) === TokenKind::Variable ? $this->t[$v]->lexeme : '';
        $mark = '';
        $t = $v;
        while ($t > $i && ($this->kind($t - 1) === TokenKind::Ellipsis || $this->kind($t - 1) === TokenKind::Ampersand)) {
            $t--;
            $mark = ($this->kind($t) === TokenKind::Ellipsis ? '...' : '&') . $mark;
        }
        $m->args[] = $mark . $name;
        $m->params .= ($m->params === '' ? '' : ', ') . $attrs . ' ' . $this->text($i, $end);
        if ($vis !== '') {
            for ($h = $v; $h < $end; $h++) {
                if ($this->kind($h) === TokenKind::OpenBrace) {
                    throw new \RuntimeException('property ' . $c->fqn() . '::' . $name . ' has hooks: a native library cannot hold one yet');
                }
            }
            $p = new LibMember('prop', \substr($name, 1), $attrs . ' ' . $this->text($from, $i), $this->text($i, $t), $vis, false, false, $readonly);
            $p->promoted = $vis;
            $p->doc = $this->doc($attr, $from);
            $c->members[] = $p;
        }
        return $end;
    }

    // ── what is written of them ───────────────────────────────────────

    /** The name the compiled body of `$fqn::$method`, or of function `$method`, is linked by. */
    public static function bodyFn(string $fqn, string $method): string
    {
        return '__mclib_' . \str_replace('\\', '_', $fqn . ($fqn === '' ? '' : '__') . $method) . '_' . \substr(\sha1($fqn === '' ? $method : $fqn), 0, 8);
    }

    /** `$out` continued at line `$line`: a declaration stands where the source has it, for reflection. */
    private static function at(string $out, int $line): string
    {
        $n = $line - 1 - \substr_count($out, "\n");
        return $out . ($n > 0 ? \str_repeat("\n", $n) : ' ');
    }

    /** What ends the type {@see declaration} puts before a doc comment */
    private const TYPED = "\x01";

    /** Doc comment `$doc` with `@var $type` in front ('' = none). */
    private static function typed(string $doc, string $type): string
    {
        return $type === '' ? $doc : '/** @var ' . $type . ' ' . self::TYPED . ($doc === '' ? '*/' : \substr($doc, 2));
    }

    /** Doc comment `$doc` as the library's source has it. */
    public static function written(?string $doc): ?string
    {
        $at = $doc === null ? false : \strpos($doc, self::TYPED);
        if ($at === false) {
            return $doc;
        }
        $own = \substr($doc, $at + 1);
        return $own === '*/' ? null : '/*' . $own;
    }

    /** `$out`, then doc comment `$doc` ending above line `$line`, then on that line. */
    private static function placed(string $out, string $doc, int $line): string
    {
        return self::at($doc === '' ? $out : self::at($out, $line - \substr_count($doc, "\n") - 1) . $doc, $line);
    }

    /** Function `$f` as the `.sig` publishes it; `$binding`: a C function's, published as written; `$void`: it returns nothing; `$bare`: without its namespace and place in the file. */
    public static function forward(LibClass $f, bool $binding, bool $void, bool $bare = false): string
    {
        $m = $f->members[0];
        $out = ($bare ? $m->doc . "\n" : self::placed('<?php ' . \str_replace("\n", ' ', $f->ctx), $m->doc, $m->line)) . self::head($m, $m->mods);
        if ($binding) {
            return $out . ($m->bare ? ';' : ' ' . ($m->body === '' ? '{}' : $m->body)) . "\n";
        }
        $args = \array_map(static fn(string $a): string => \ltrim($a, '&'), $m->args);
        $out .= ' { ' . (!$void && self::returns('', \strtolower($m->ret)) ? 'return ' : '') . '\\' . self::bodyFn('', $f->fqn()) . '(' . \implode(', ', $args) . ');';
        return ($bare ? $out : self::at($out, $m->endLine)) . "}\n";
    }

    /**
     * `$c` as the `.sig` publishes it.
     * @param array<string, string> $types property → the type its slot was compiled with, where the declaration does not say it
     * @param array<string, bool> $void the methods (`C__m`) that return nothing
     */
    public static function declaration(LibClass $c, array $types, array $void, bool $bare = false): string
    {
        $out = self::placed('<?php ' . \str_replace("\n", ' ', $c->ctx), $c->doc, $c->line) . $c->head . ' {';
        foreach ($c->members as $m) {
            if ($m->kind === 'const' || $m->kind === 'case') {
                $out = self::placed($out, $m->doc, $m->line) . $m->mods . ' ' . $m->type . ';';
            } elseif ($m->kind === 'prop') {
                $d = self::typed($m->doc, $types[$m->name] ?? '');
                $out = ($m->promoted === '' ? self::placed($out, $d, $m->line) : $out . ' ' . $d . ' ')
                    . $m->mods . ' ' . $m->type . ' $' . $m->name . ($m->default === '' ? '' : ' = ' . $m->default) . ';';
            } else {
                $out = self::placed($out, $m->doc, $m->line) . self::head($m, $m->mods);
                if ($m->bare) {
                    $out .= ';';
                    continue;
                }
                $args = $m->static ? [] : ['$this'];
                foreach ($m->args as $a) {
                    $args[] = \str_starts_with($a, '...') ? $a : \ltrim($a, '&');
                }
                $r = \strtolower($m->ret);
                $out .= ' { ' . ($m->static && $m->lateBound ? '\\__mc_lsb(static::class); ' : '') . (!isset($void[$c->fqn() . '__' . $m->name]) && self::returns($m->name, $r) ? 'return ' : '') . '\\' . self::bodyFn($c->fqn(), $m->name) . '(' . \implode(', ', $args) . ');';
                $out = self::at($out, $m->endLine) . '}';
            }
        }
        $out = self::at($out . ' ' . \str_replace("\n", ' ', $c->added), $c->endLine) . "}\n";
        // (`$bare` as {@see forward}'s)
        return $bare ? (string)\preg_replace('/\n\s*\n+/', "\n", \substr($out, \strlen('<?php ' . $c->ctx))) : $out;
    }

    /** The called class of a static method that asks for it: set by its declaration, taken by its body before anything else runs. */
    public const LSB = 'function __mc_lsb(?string $c = null): string { static $v = \'\'; if ($c !== null) { $v = $c; } return $v; }';

    private static function returns(string $method, string $ret): bool
    {
        return $ret !== 'void' && $ret !== 'never' && !\in_array(\strtolower($method), ['__construct', '__destruct', '__clone'], true);
    }

    private static function head(LibMember $m, string $mods): string
    {
        return $mods . ' function ' . $m->type . $m->name . '(' . $m->params . ')' . ($m->ret === '' ? '' : ': ' . $m->ret);
    }

    /** What {@see world} calls a class nobody knows */
    public const WORLD = '__mcopen_';

    /** The class of the library a stand-in is a subclass of, `$class` itself otherwise. */
    public static function real(string $class): string
    {
        $at = \strpos($class, self::WORLD);
        $i = $at === false ? '' : \substr($class, $at + \strlen(self::WORLD) + 1);
        return $i !== '' && \ctype_digit($i) && NativeLib::$source !== null ? NativeLib::$source->classes[(int)$i]->fqn() : \ltrim($class, '\\');
    }

    /**
     * The rest of the world, as a library's front end must imagine it: a subclass of every class it may extend, whose methods
     * and stores do anything, and calls of everything published with any argument. Inference reads it like the library's own
     * code, so nothing it proves of a published type rests on the library being the whole program. None of it is compiled.
     */
    public function world(): string
    {
        $n = self::WORLD;
        $out = 'function ' . $n . 'any(mixed $x = null): mixed { static $v = null; $t = $v; $v = $x; return $t; }' . "\n";
        $src = '';
        foreach ($this->classes as $i => $c) {
            if ($c->kind === 'trait') {
                continue;
            }
            $src .= "namespace " . $c->ns . " {\n" . \substr($c->ctx, \str_starts_with($c->ctx, 'namespace ') ? \strlen('namespace ' . $c->ns . ";\n") : 0);
            $calls = '';
            $body = '';
            foreach ($c->members as $m) {
                if ($m->kind === 'prop' && $m->vis !== 'private' && !$m->readonly) {
                    $calls .= ($m->static ? 'self::$' : '$this->') . $m->name . ' = \\' . $n . "any();\n";
                }
                if ($m->kind !== 'method' || $m->vis === 'private') {
                    continue;
                }
                $pass = [];
                $keep = '';
                foreach ($m->args as $k => $a) {
                    $var = '$' . 'v' . (string)$k;
                    if (\str_contains($a, '...')) {
                        $pass[] = '\\' . $n . 'any()';
                    } elseif (\str_starts_with($a, '&')) {
                        $calls .= $var . ' = \\' . $n . 'any(); ';
                        $pass[] = $var;
                    } else {
                        $pass[] = '\\' . $n . 'any()';
                    }
                    $keep .= '\\' . $n . 'any(' . \ltrim($a, '&.') . '); ';
                    if (\str_starts_with($a, '&')) {
                        $keep .= \ltrim($a, '&.') . ' = \\' . $n . 'any(); ';
                    }
                }
                $args = \implode(', ', $pass);
                if ($m->name === '__construct') {
                    if (!$c->abstract) {
                        $calls .= '\\' . $n . 'any(new \\' . $c->fqn() . '(' . $args . "));\n";
                    }
                } elseif (!$m->bare || !$m->static) {
                    $call = ($m->static ? '\\' . $c->fqn() . '::' : '$this->') . $m->name . '(' . $args . ')';
                    $calls .= (\in_array(\strtolower($m->ret), ['void', 'never'], true) ? $call : '\\' . $n . 'any(' . $call . ')') . ";\n";
                }
                if (!$m->final && !$c->final && ($m->name !== '__construct' || $m->bare)) {
                    $mods = $m->vis . ($m->static ? ' static' : '');
                    $r = \strtolower($m->ret);
                    // (`self` is the class that declares it)
                    $h = clone $m;
                    $own = static fn(string $s): string => (string)\preg_replace('/(?<![\w$\\\\>:])self(?!\s*::|\w)/i', '\\\\' . \str_replace('\\', '\\\\', $c->fqn()), $s);
                    $h->params = $own($m->params);
                    $h->ret = $own($m->ret);
                    $body .= self::head($h, $mods) . ' { ' . $keep . ($r === 'never' ? 'throw new \\Exception();' : (self::returns($m->name, $r) ? 'return \\' . $n . 'any();' : '')) . " }\n";
                }
            }
            if ($c->final) {
                // (a final class or an enum: used from outside only)
                $calls = \str_replace(['$this->', 'self::$'], ['$o->', '\\' . $c->fqn() . '::$'], $calls);
                $src .= 'function ' . $n . 'use' . (string)$i . '(\\' . $c->fqn() . ' $o): void { \\' . $n . 'any($o); ' . self::publicOnly($c, $calls) . " }\n}\n";
                continue;
            }
            // (a class from inside a block is declared late, and so must be what extends it)
            $src .= ($c->nested ? 'if (\\' . $n . "any()) {\n" : '') . 'abstract ' . ($c->readonly ? 'readonly ' : '') . 'class ' . $n . 'b' . (string)$i . ($c->kind === 'interface' ? ' implements \\' : ' extends \\') . $c->fqn() . " {\n" . $body
                . 'function ' . $n . 'use(): void { \\' . $n . 'any($this); ' . $calls . "}\n}\n"
                . ($c->readonly ? 'readonly ' : '') . 'class ' . $n . 'c' . (string)$i . ' extends ' . $n . 'b' . (string)$i . " {}\n" . ($c->nested ? "}\n" : '')
                . 'function ' . $n . 'use' . (string)$i . '(\\' . $c->fqn() . ' $o): void { \\' . $n . 'any($o); if ($o instanceof ' . $n . 'c' . (string)$i . ') { $o->' . $n . "use(); } }\n}\n";
        }
        return "<?php\nnamespace {\n" . $out . self::LSB . "\n}\n" . $src;
    }

    /** The lines of `$calls` that name no protected member of `$c`. */
    private static function publicOnly(LibClass $c, string $calls): string
    {
        foreach ($c->members as $m) {
            if ($m->vis === 'protected') {
                $calls = \preg_replace('/^.*(->|::\$?)' . \preg_quote($m->name, '/') . '\b.*$/m', '', $calls) ?? $calls;
            }
        }
        return $calls;
    }
}
