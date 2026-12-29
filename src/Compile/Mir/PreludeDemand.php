<?php

namespace Compile\Mir;

use Lexer\Lexer;
use Lexer\Token;
use Lexer\TokenKind;

/**
 * What a program actually DEMANDS of the prelude — asked of the token stream,
 * never of the raw bytes.
 *
 * The gates used to be `strpos($source, 'var_dump(')`. A substring search cannot
 * tell a CALL from a MENTION, and this compiler is made of the names it
 * implements: the literal in a doc comment explaining the gate was itself enough
 * to pull the whole var_dump runtime (per-class `__mir_dump_object`, ~58k IR
 * lines) into the compiler's own binary. Lexing once and asking for real syntax
 * — an Identifier followed by `(`, not preceded by `function` / `->` / `::` /
 * `new` — makes that mistake impossible rather than unlikely.
 *
 * Comments and string literals are not code, so they demand nothing; the one
 * exception is `{$expr}` interpolation, whose inner source IS re-lexed.
 */
final class PreludeDemand
{
    /** @var array<string,bool> lowercased global function names called */
    private array $calls = [];
    /** @var array<string,bool> lowercased method names called through `->` / `?->` */
    private array $methods = [];
    /** @var array<string,bool> lowercased identifiers appearing anywhere in code */
    private array $names = [];
    /** @var array<string,bool> the same minus member names (`->name`, `?->name`, `::name`): what a name family (mentionsPrefix) matches */
    private array $globalNames = [];
    /** @var array<string,bool> PDO driver schemes (pgsql, mysql, sqlite) a `new PDO('<scheme>:..')` / `PDO::connect(..)` site spells literally */
    private array $dsnSchemes = [];
    /** A construction site whose first argument does not start with a literal `<driver>:` (or a subclass of PDO): the driver is a run-time matter. */
    private bool $dsnDynamic = false;
    private bool $dsnSites = false;
    /** `yield from` occurs: its lowering calls the prelude's `__mc_yf_gen`. */
    private bool $yieldFrom = false;

    public function usesYieldFrom(): bool
    {
        return $this->yieldFrom;
    }

    /** Any `yield`: the program defines a generator. */
    private bool $yields = false;

    /** Any `...`: a spread (or a variadic — the gate over-approximates). */
    private bool $ellipsis = false;

    /** Any `...` — spread or variadic. */
    public function usesEllipsis(): bool
    {
        return $this->ellipsis;
    }

    /** A `...` spread could meet a Traversable operand: the program has both an
     *  ellipsis and a generator or an iterator name. */
    public function maySpreadTraversable(): bool
    {
        return $this->ellipsis && ($this->yields || $this->mentionsAny([
            'Traversable', 'Iterator', 'IteratorAggregate', 'Generator', 'ArrayIterator', 'ArrayObject',
        ]));
    }

    /** @var array<string,bool> variable names, `$` included */
    private array $vars = [];

    /** @param string[] $sources */
    public function __construct(array $sources)
    {
        $this->consts = LiteralNames::consts($sources);
        foreach ($sources as $src) {
            $this->scan($src);
        }
    }

    /** @return string[] every global function called, lowercase */
    public function called(): array
    {
        $out = [];
        foreach ($this->calls as $n => $_) { $out[] = (string)$n; }
        \sort($out);
        return $out;
    }

    /** A global function CALL: `name(`, `\name(`. Not a definition, method or static call. */
    public function calls(string $name): bool
    {
        return isset($this->calls[\strtolower($name)]);
    }

    /** True when the program calls ANY of `$names`. @param string[] $names */
    public function callsAny(array $names): bool
    {
        foreach ($names as $n) {
            if (isset($this->calls[\strtolower($n)])) { return true; }
        }
        return false;
    }

    /** An instance-method CALL: `->name(` or `?->name(`. */
    public function callsMethod(string $name): bool
    {
        return isset($this->methods[\strtolower($name)]);
    }

    /** True when the program calls ANY of `$names` as a method. @param string[] $names */
    public function callsAnyMethod(array $names): bool
    {
        foreach ($names as $n) {
            if (isset($this->methods[\strtolower($n)])) { return true; }
        }
        return false;
    }

    private const TRACE = ['gettrace' => true, 'gettraceasstring' => true, 'debug_backtrace' => true, 'debug_print_backtrace' => true];

    /** @var array<string, bool> the {@see TRACE} names used other than by a plain call: spelled by a string ({@see LiteralNames}) that may be called, or `X::name(` */
    private array $traceNames = [];

    /** @var array<string, string[]> {@see LiteralNames::consts} */
    private array $consts = [];

    /** The program calls `debug_backtrace`, or spells it in a string it may call. */
    public function queriesBacktrace(): bool
    {
        return isset($this->traceNames['debug_backtrace']) || isset($this->calls['debug_backtrace']);
    }

    /**
     * The program queries a call stack. A dynamic call alone does not count: a name put together from run-time data gets an empty
     * trace (docs/differences.md).
     */
    public function queriesTrace(): bool
    {
        return $this->traceNames !== [] || $this->callsAnyMethod(['getTrace', 'getTraceAsString'])
            || $this->callsAny(['debug_backtrace', 'debug_print_backtrace']);
    }

    /** The identifier occurs as CODE (a type hint, a `new`, a static receiver) — never in a comment or a string. */
    public function mentions(string $name): bool
    {
        return isset($this->names[\strtolower($name)]);
    }

    /**
     * A string literal that is exactly a mysqli name (`'mysqli'`, `'\\mysqli_connect'`, `'MYSQLI_ASSOC'`) USED as a name:
     * the first argument of a name probe (`class_exists('mysqli')`, `new ReflectionClass('mysqli')`) or the value of an
     * assignment (`$cls = 'mysqli'; new $cls`). A literal compared against (`$ext === 'mysqli'`) or handed to any other
     * call is data, not a use: the compiler's own source spells 'mysqli' that way and must not link the extension.
     */
    private bool $mysqliLit = false;

    private const NAME_PROBES = ['class_exists' => true, 'interface_exists' => true, 'enum_exists' => true, 'function_exists' => true,
        'is_callable' => true, 'defined' => true, 'constant' => true, 'method_exists' => true, 'property_exists' => true,
        'is_a' => true, 'is_subclass_of' => true, 'class_implements' => true, 'class_parents' => true, 'get_class_methods' => true];

    private const CALLABLE_TAKERS = ['call_user_func' => true, 'call_user_func_array' => true, 'array_map' => true,
        'is_callable' => true, 'function_exists' => true, 'iterator_apply' => true, 'register_shutdown_function' => true,
        'set_error_handler' => true, 'set_exception_handler' => true, 'spl_autoload_register' => true, 'forward_static_call' => true];

    /**
     * A string literal that spells a function name in a callable position: assigned (`$f = 'sort'`), returned,
     * a ternary arm, or the first argument of a callable-taking function. The run-time call `$f(...)` reaches the
     * prelude body only if the gate saw the name, and a literal anywhere else (a table key, a comparison, a list
     * of names the compiler itself carries) is data that must not pull a prelude file in.
     * @param Token[] $toks
     */
    private static function literalUsedAsCallable(array $toks, int $i): bool
    {
        return \preg_match('/^["\']\\\\?[A-Za-z_][A-Za-z0-9_]*["\']$/', $toks[$i]->lexeme) === 1 && self::callablePosition($toks, $i)
            && ($i + 1 >= \count($toks) || $toks[$i + 1]->kind !== TokenKind::Dot);
    }

    /** @param Token[] $toks */
    private static function callablePosition(array $toks, int $i): bool
    {
        if ($i < 1) { return false; }
        $p = $toks[$i - 1];
        if ($p->kind === TokenKind::Equals || $p->kind === TokenKind::Question || $p->kind === TokenKind::Colon) { return true; }
        if ($p->kind === TokenKind::Keyword) { return \strtolower($p->lexeme) === 'return'; }
        return $p->kind === TokenKind::OpenParen && $i >= 2 && $toks[$i - 2]->kind === TokenKind::Identifier
            && isset(self::CALLABLE_TAKERS[\strtolower($toks[$i - 2]->lexeme)]);
    }

    /** @param Token[] $toks */
    private static function literalUsedAsName(array $toks, int $i): bool
    {
        if ($i < 1) { return false; }
        $p = $toks[$i - 1]->kind;
        if ($p === TokenKind::Equals) { return true; }
        if ($p !== TokenKind::OpenParen || $i < 2 || $toks[$i - 2]->kind !== TokenKind::Identifier) { return false; }
        $f = \strtolower($toks[$i - 2]->lexeme);
        return isset(self::NAME_PROBES[$f]) || \str_starts_with($f, 'reflection');
    }

    /** Some class / function / constant name occurring as code starts with `$prefix` (lowercase): a whole family of names, such as mysqli*. A member name (`$x->mysqliSrc`) is not one. */
    public function mentionsPrefix(string $prefix): bool
    {
        if ($prefix === 'mysqli' && $this->mysqliLit) { return true; }
        foreach ($this->globalNames as $n => $_) {
            if (\str_starts_with(\strval($n), $prefix)) { return true; }
        }
        return false;
    }

    /** True when ANY of `$names` occurs as code. @param string[] $names */
    public function mentionsAny(array $names): bool
    {
        foreach ($names as $n) {
            if (isset($this->names[\strtolower($n)])) { return true; }
        }
        return false;
    }

    /**
     * Which PDO drivers the program can open, decided from its construction sites. True when every site (`new PDO(..)`,
     * `PDO::connect(..)`) starts its DSN with a literal `<driver>:` and one of them names $driver; a program with no site
     * at all, or with any site whose scheme is not literal (a variable, a call, `extends PDO`), may open any driver.
     */
    public function opensDriver(string $driver): bool
    {
        if (!$this->dsnSites || $this->dsnDynamic) { return true; }
        return isset($this->dsnSchemes[$driver]);
    }

    /** @param Token[] $toks */
    private function noteDsnSite(array $toks, int $i, int $n): void
    {
        $j = $i - 1;
        if ($j >= 0 && $toks[$j]->kind === TokenKind::Backslash) { $j = $j - 1; }
        $prev = $j >= 0 ? $toks[$j] : null;
        $arg = -1;
        // `use PDO as Db;` hides every later `new Db(..)`; `Pool::pdo('pgsql:..')` (Async\Pool) opens a PDO from inside the prelude.
        // Neither site can be read, so the driver is a run-time matter.
        if (($i + 1 < $n && $toks[$i + 1]->kind === TokenKind::Keyword && \strtolower($toks[$i + 1]->lexeme) === 'as')
            || ($prev !== null && $prev->kind === TokenKind::DoubleColon && $i + 1 < $n && $toks[$i + 1]->kind === TokenKind::OpenParen)) {
            $this->dsnSites = true;
            $this->dsnDynamic = true;
            return;
        }
        if ($prev !== null && $prev->kind === TokenKind::Keyword && \strtolower($prev->lexeme) === 'new'
            && $i + 2 < $n && $toks[$i + 1]->kind === TokenKind::OpenParen) {
            $arg = $i + 2;
        } elseif ($prev !== null && $prev->kind === TokenKind::Keyword && \strtolower($prev->lexeme) === 'extends') {
            $this->dsnSites = true;
            $this->dsnDynamic = true;
            return;
        } elseif ($i + 4 < $n && $toks[$i + 1]->kind === TokenKind::DoubleColon && $toks[$i + 2]->kind === TokenKind::Identifier
            && \strtolower($toks[$i + 2]->lexeme) === 'connect' && $toks[$i + 3]->kind === TokenKind::OpenParen) {
            $arg = $i + 4;
        }
        if ($arg < 0) { return; }
        $this->dsnSites = true;
        $t = $toks[$arg];
        if ($t->kind === TokenKind::StringLiteral) {
            $l = \strtolower(\substr($t->lexeme, 1));
            foreach (["pgsql", "mysql", "sqlite"] as $d) {
                if (\substr($l, 0, \strlen($d) + 1) === $d . ':') { $this->dsnSchemes[$d] = true; return; }
            }
        }
        $this->dsnDynamic = true;
    }

    /** A class-name lookup (`class_exists`, `new ReflectionClass`, …) whose name is computed at run time. */
    private bool $dynClassLookup = false;

    /** `$x instanceof $t` / `instanceof (expr)` / `is_a($x, <not a literal>)`: a class test against a run-time class. */
    private bool $dynInstanceof = false;

    public function dynInstanceof(): bool
    {
        return $this->dynInstanceof;
    }

    /**
     * `is_a(` / `is_subclass_of(` at `$at` (the `(`): is its second argument something other than a string literal, its
     * first a string literal (a class-name subject) or is there a third (allow_string)? Each needs the class registry.
     * @param Token[] $toks
     */
    private static function dynClassArg(array $toks, int $at, int $n): bool
    {
        if ($at + 1 < $n && $toks[$at + 1]->kind === TokenKind::StringLiteral) {
            return true;
        }
        $depth = 0;
        $commas = 0;
        for ($j = $at + 1; $j < $n; $j++) {
            $k = $toks[$j]->kind;
            if ($k === TokenKind::OpenParen || $k === TokenKind::OpenBracket || $k === TokenKind::OpenBrace) {
                $depth++;
            } elseif ($k === TokenKind::CloseParen || $k === TokenKind::CloseBracket || $k === TokenKind::CloseBrace) {
                if ($depth === 0) {
                    return false;
                }
                $depth--;
            } elseif ($k === TokenKind::Comma && $depth === 0) {
                if (++$commas > 1) {
                    return true;
                }
                $nk = $j + 2 < $n ? $toks[$j + 2]->kind : '';
                if (!($j + 1 < $n && $toks[$j + 1]->kind === TokenKind::StringLiteral && ($nk === TokenKind::CloseParen || $nk === TokenKind::Comma))) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Any built-in class may be asked for by a name the source never spells, so
     * the demand-gated class families (array / SPL / DateTime) must all exist.
     */
    public function dynClassLookup(): bool
    {
        return $this->dynClassLookup;
    }

    /**
     * The class-name argument of a lookup call: a literal names its class (a
     * string is otherwise not code, so the prelude gates would never see it);
     * anything else is a run-time name.
     *
     * @param Token[] $toks
     */
    private function noteClassNameArg(array $toks, int $at, int $n): void
    {
        if ($at < $n && $toks[$at]->kind === TokenKind::StringLiteral) {
            $lx = $toks[$at]->lexeme;
            $q = \substr($lx, 0, 1);
            if (($q === "'" || $q === '"') && \substr($lx, -1) === $q && \strpos($lx, '$') === false) {
                $name = \strtolower(\ltrim(\str_replace('\\\\', '\\', \substr($lx, 1, \strlen($lx) - 2)), '\\'));
                $this->names[$name] = true;
                return;
            }
        }
        $this->dynClassLookup = true;
    }

    /** The variable `$name` occurs (pass the bare name, no `$`). */
    public function usesVar(string $name): bool
    {
        return isset($this->vars['$' . $name]);
    }

    /**
     * The global `function name(` definitions in a prelude source. A prelude
     * module gates on what it PROVIDES, so adding a function to the file needs
     * no second edit in the gate.
     *
     * Lexing every gated prelude file costs ~50 ms per compile and the answer is
     * a pure function of the file and the compiler, so it is kept on disk beside
     * the object cache, keyed by both. Any cache error is a miss.
     *
     * @return string[] lowercased names
     */
    public static function definedFunctions(string $src): array
    {
        if ($src === '') { return []; }
        // A small file scans faster than its cache entry is looked up, and every new program would leave one.
        if (\strlen($src) < 8192) { return self::scanDefinedFunctions($src); }
        $path = '';
        try {
            $exe = \Manticore\self_exe_id();
            if ($exe !== '') {
                $path = \dirname(\Manticore\obj_cache_dir()) . '/demand/' . \sha1("df1\0" . $exe . "\0" . $src) . '.txt';
                if (\file_exists($path)) {
                    $c = \file_get_contents($path);
                    if (\is_string($c)) {
                        return $c === '' ? [] : \explode("\n", $c);
                    }
                }
            }
        } catch (\Throwable $e) {
            $path = '';
        }
        $out = self::scanDefinedFunctions($src);
        if ($path !== '') {
            try {
                $dir = \dirname($path);
                if (!\is_dir($dir)) { \mkdir($dir, 0777, true); }
                $txt = \implode("\n", $out);
                $tmp = $path . '.tmp' . (string)\Manticore\getpid();
                if (\file_put_contents($tmp, $txt) === \strlen($txt)) { \rename($tmp, $path); }
                \Manticore\side_cache_prune($dir);
            } catch (\Throwable $e) {
                // not cached
            }
        }
        return $out;
    }

    /** @return string[] */
    private static function scanDefinedFunctions(string $src): array
    {
        $lx = new Lexer();
        try {
            // A prelude file is a FRAGMENT: several of them (errors, sapi,
            // session, ob, binary, http, buffer) open with a comment instead of
            // a tag, because they were only ever meant to be spliced into a unit
            // that had already opened one. Scanned the ordinary way they are
            // literal OUTPUT, this returns nothing, and the gate that asks "does
            // the program call anything this file defines" answers no — so the
            // file is never injected and its functions are undefined at runtime.
            $toks = $lx->scan($src, true);
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        $n = \count($toks);
        $i = 0;
        // Only the GLOBAL namespace gates. A `namespace X {` block is skipped to
        // its matching brace; a bare `namespace X;` hides everything after it.
        $depth = 0;
        $skipTo = -1;        // brace depth at which a named block closes
        while ($i + 2 < $n) {
            $t = $toks[$i];
            if ($t->kind === TokenKind::OpenBrace) { $depth = $depth + 1; $i = $i + 1; continue; }
            if ($t->kind === TokenKind::CloseBrace) {
                $depth = $depth - 1;
                if ($skipTo >= 0 && $depth === $skipTo) { $skipTo = -1; }
                $i = $i + 1;
                continue;
            }
            if ($t->kind === TokenKind::Keyword && \strtolower($t->lexeme) === 'namespace') {
                // `namespace\foo(...)` is a RELATIVE call, not a declaration —
                // the Backslash right after the keyword is the tell. Skip past
                // the keyword and let the normal walk see the rest.
                if ($i + 1 < $n && $toks[$i + 1]->kind === TokenKind::Backslash) {
                    $i = $i + 1;
                    continue;
                }
                // `namespace {` = global; `namespace A\B {` = named block; `namespace A\B;` = rest of file.
                $j = $i + 1;
                $named = false;
                while ($j < $n && $toks[$j]->kind !== TokenKind::OpenBrace && $toks[$j]->kind !== TokenKind::Semicolon) {
                    if ($toks[$j]->kind === TokenKind::Identifier) { $named = true; }
                    $j = $j + 1;
                }
                if ($j < $n && $toks[$j]->kind === TokenKind::Semicolon && $named) { return $out; }
                if ($j < $n && $toks[$j]->kind === TokenKind::OpenBrace && $named) { $skipTo = $depth; }
                $i = $j;
                continue;
            }
            if ($skipTo >= 0) { $i = $i + 1; continue; }
            if ($t->kind !== TokenKind::Keyword || \strtolower($t->lexeme) !== 'function') {
                $i = $i + 1;
                continue;
            }
            // A method is preceded by a modifier — the prelude's global functions are not.
            $pw = $i > 0 ? \strtolower($toks[$i - 1]->lexeme) : '';
            $isMethod = $pw === 'public' || $pw === 'private' || $pw === 'protected'
                || $pw === 'static' || $pw === 'abstract' || $pw === 'final';
            if (!$isMethod
                && $toks[$i + 1]->kind === TokenKind::Identifier
                && $toks[$i + 2]->kind === TokenKind::OpenParen) {
                $out[] = \strtolower($toks[$i + 1]->lexeme);
            }
            $i = $i + 1;
        }
        return $out;
    }

    private function scan(string $src): void
    {
        $lx = new Lexer();
        // A lex failure is not this pass's business — the parser reports it next,
        // with a position. Demand nothing and let it through.
        try {
            $toks = $lx->scan($src);
        } catch (\Throwable $e) {
            return;
        }
        $this->walk($toks);
    }

    /** @param Token[] $toks */
    private function walk(array $toks): void
    {
        $n = \count($toks);
        $i = 0;
        $useEnd = 0;
        while ($i < $n) {
            $t = $toks[$i];
            $kind = $t->kind;
            if (LiteralNames::starts($toks, $i, $n)) {
                $last = $i;
                foreach (LiteralNames::at($toks, $i, $n, $this->consts, $last) as $v) {
                    $v = \strtolower(\ltrim($v, '\\'));
                    if (isset(self::TRACE[$v]) && !LiteralNames::isData($toks, $i, $last, $n)) { $this->traceNames[$v] = true; }
                    // (one literal alone: below)
                    if ($last > $i && self::callablePosition($toks, $i) && \preg_match('/^[a-z_]\w*$/', $v) === 1) { $this->calls[$v] = true; }
                }
            }
            if ($kind === TokenKind::Variable) {
                $this->vars[$t->lexeme] = true;
                $i = $i + 1;
                continue;
            }
            if ($kind === TokenKind::StringLiteral) {
                if (!$this->mysqliLit && \preg_match('/^["\']\\\\{0,2}mysqli(_\\w+)?["\']$/i', $t->lexeme) === 1 && self::literalUsedAsName($toks, $i)) {
                    $this->mysqliLit = true;
                }
                $this->walkInterpolation($t->lexeme);
                if (\substr($t->lexeme, 1, -1) === 'error_handler') { $this->names['error_handler:literal'] = true; }
                if (self::literalUsedAsCallable($toks, $i)) {
                    $this->calls[\strtolower(\ltrim(\substr($t->lexeme, 1, -1), '\\'))] = true;
                }
                $i = $i + 1;
                continue;
            }
            if ($kind === TokenKind::Keyword && \strtolower($t->lexeme) === 'yield') {
                $this->yields = true;
                if ($i + 1 < $n && \strtolower($toks[$i + 1]->lexeme) === 'from') {
                    $this->yieldFrom = true;
                }
            }
            if ($kind === TokenKind::Ellipsis) { $this->ellipsis = true; }
            // `use function f as g, \h as k;`: `g()` calls f (a namespaced name counts too: harmless)
            if ($kind === TokenKind::Keyword && \strtolower($t->lexeme) === 'use' && $i + 1 < $n && \strtolower($toks[$i + 1]->lexeme) === 'function') {
                $useEnd = $i;
                while ($useEnd < $n && $toks[$useEnd]->kind !== TokenKind::Semicolon) { $useEnd = $useEnd + 1; }
            }
            // `new $cls(...)` / `new ($expr)`: the class is a run-time name.
            if ($kind === TokenKind::Keyword && \strtolower($t->lexeme) === 'new' && $i + 1 < $n
                && ($toks[$i + 1]->kind === TokenKind::Variable || $toks[$i + 1]->kind === TokenKind::OpenParen)) {
                $this->dynClassLookup = true;
            }
            if ($kind === TokenKind::Keyword && \strtolower($t->lexeme) === 'instanceof' && $i + 1 < $n
                && ($toks[$i + 1]->kind === TokenKind::Variable || $toks[$i + 1]->kind === TokenKind::OpenParen)) {
                $this->dynInstanceof = true;
            }
            if ($kind !== TokenKind::Identifier) {
                $i = $i + 1;
                continue;
            }
            $lower = \strtolower($t->lexeme);
            $this->names[$lower] = true;
            if (($lower === 'is_a' || $lower === 'is_subclass_of') && $i + 1 < $n && $toks[$i + 1]->kind === TokenKind::OpenParen
                && self::dynClassArg($toks, $i + 1, $n)) {
                $this->dynInstanceof = true;
            }
            $pm = $i > 0 ? $toks[$i - 1]->kind : '';
            if ($pm !== TokenKind::Arrow && $pm !== TokenKind::NullsafeArrow && $pm !== TokenKind::DoubleColon) { $this->globalNames[$lower] = true; }
            if ($lower === 'pdo') { $this->noteDsnSite($toks, $i, $n); }
            if ($i < $useEnd && $i + 1 < $n && \strtolower($toks[$i + 1]->lexeme) === 'as') { $this->calls[$lower] = true; }
            if ($i + 1 >= $n || $toks[$i + 1]->kind !== TokenKind::OpenParen) {
                $i = $i + 1;
                continue;
            }
            // `name(` — classify by what precedes it.
            $prev = $i > 0 ? $toks[$i - 1] : null;
            $pk = $prev === null ? '' : $prev->kind;
            $pw = $prev === null ? '' : \strtolower($prev->lexeme);
            if ($pk === TokenKind::Keyword && $pw === 'new') {
                if ($lower === 'reflectionclass' || $lower === 'reflectionmethod'
                    || $lower === 'reflectionproperty' || $lower === 'reflectionclassconstant') {
                    $this->noteClassNameArg($toks, $i + 2, $n);
                }
            } elseif ($pk !== TokenKind::Arrow && $pk !== TokenKind::NullsafeArrow && $pk !== TokenKind::DoubleColon && !($pk === TokenKind::Keyword && $pw === 'function')
                && ($lower === 'class_exists' || $lower === 'interface_exists' || $lower === 'enum_exists'
                    || $lower === 'trait_exists' || $lower === 'class_alias')) {
                $this->noteClassNameArg($toks, $i + 2, $n);
            }
            if ($pk === TokenKind::Arrow || $pk === TokenKind::NullsafeArrow) {
                $this->methods[$lower] = true;
            } elseif ($pk === TokenKind::DoubleColon) {
                // `Foo::name(` — a static call, not the global function; `parent::getTrace()` is the method.
                if (isset(self::TRACE[$lower])) { $this->traceNames[$lower] = true; }
            } elseif ($pk === TokenKind::Keyword && ($pw === 'function' || $pw === 'new')) {
                // a definition / a constructor.
            } else {
                // Every other predecessor (`return`, `echo`, `(`, `,`, `\`, …) is a call.
                $this->calls[$lower] = true;
            }
            $i = $i + 1;
        }
    }

    /**
     * `"... {$obj->getTrace()} ..."` — the parser re-parses the braced inner
     * source, so the demand is real. Heredocs arrive here too (the Lexer
     * normalises them to a double-quoted StringLiteral).
     */
    private function walkInterpolation(string $lex): void
    {
        if (\substr($lex, 0, 1) !== '"') { return; }
        $n = \strlen($lex);
        $i = 0;
        while ($i < $n) {
            if (\substr($lex, $i, 2) !== '{$') { $i = $i + 1; continue; }
            $depth = 1;
            $j = $i + 1;
            while ($j < $n) {
                $c = \substr($lex, $j, 1);
                if ($c === '{') { $depth = $depth + 1; }
                if ($c === '}') {
                    $depth = $depth - 1;
                    if ($depth === 0) { break; }
                }
                $j = $j + 1;
            }
            $inner = \substr($lex, $i + 1, $j - $i - 1);
            $this->scan("<?php " . $inner . ";");
            $i = $j + 1;
        }
    }
}
