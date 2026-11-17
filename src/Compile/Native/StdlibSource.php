<?php

namespace Compile\Native;

use Lexer\Lexer;
use Lexer\TokenKind;

/**
 * The stdlib for a native compile, as SOURCE: the PHP bodies of `src/Runtime/**.php`
 * that the program can reach, cut out of their files and handed to the front end as one
 * extra unit (`docs/design/native/stdlib.md`). The LLVM path links `lib/manticore_stdlib.o`
 * and sees the stdlib only through its `.sig` externs; native never links that object, so
 * each function it calls must be compiled from its body here.
 *
 * Index: every file is lexed once into top-level units (function, class, const), each with
 * its namespace, its file's `use` lines, its source lines and the identifiers it mentions.
 * Demand: the closure over those identifiers from a root set (the program's identifiers),
 * by bare lowercased name — an over-approximation (a mention is not a call), never an
 * under-approximation inside the stdlib. The native reachable walk prunes the rest; the
 * front end pays for what the closure takes.
 */
final class StdlibSource
{
    /** @var array<int, string> unit → namespace */
    private array $ns = [];
    /** @var array<int, string> unit → bare lowercased name */
    private array $name = [];
    /** @var array<int, string> unit → kind: f function, c class-like, k const */
    private array $kind = [];
    /** @var array<int, string> unit → source text */
    private array $text = [];
    /** @var array<int, string[]> unit → identifiers it mentions (bare, lowercased) */
    private array $deps = [];
    /** @var array<int, int> unit → file */
    private array $file = [];
    /** @var array<int, string> file → its `use` statements */
    private array $uses = [];
    /** @var array<string, int[]> bare lowercased name → units */
    private array $byName = [];

    /** @param string[] $files stdlib sources */
    public function __construct(array $files)
    {
        foreach ($files as $src) {
            $this->index($src);
        }
    }

    /**
     * The stdlib sources (`src/Runtime`, as the stdlib build reads them) plus the native-only PHP runtime
     * (`prelude/native/*.php`: bodies for codegen builtins the stdlib has no twin of).
     */
    public static function load(): self
    {
        $files = \Manticore\discover_stdlib_files();
        $probe = \Manticore\find_prelude_path('native/math.php');
        if ($probe !== '') {
            foreach (\Manticore\read_stdlib_dir(\dirname($probe)) as $src) {
                $files[] = $src;
            }
        }
        return new self($files);
    }

    /** A function (or class) unit is defined under bare lowercased name `$n`. */
    public function has(string $n): bool
    {
        return isset($this->byName['f:' . $n]);
    }

    /**
     * The demand key of identifier token `$i`: `f:name` for a call / `new` / static access (a
     * function or class unit answers it), `r:name` for any other mention (a class or const unit
     * answers it), '' for a member name. A non-call mention never pulls a function.
     * @param \Lexer\Token[] $toks
     */
    private static function key(array $toks, int $i, int $n): string
    {
        $pk = $i > 0 ? $toks[$i - 1]->kind : '';
        if ($pk === TokenKind::Arrow || $pk === TokenKind::NullsafeArrow || $pk === TokenKind::DoubleColon) {
            return '';
        }
        $nk = $i + 1 < $n ? $toks[$i + 1]->kind : '';
        $name = \strtolower($toks[$i]->lexeme);
        if ($nk === TokenKind::OpenParen || $nk === TokenKind::DoubleColon
            || ($pk === TokenKind::Keyword && \strtolower($toks[$i - 1]->lexeme) === 'new')) {
            return 'f:' . $name;
        }
        return 'r:' . $name;
    }

    /**
     * Demand keys of a source ({@see key}): the roots.
     * @return array<string, bool>
     */
    public static function mentions(string $src): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        try {
            $toks = (new Lexer())->scan($src);
        } catch (\Throwable $e) {
            return $out;
        }
        $n = \count($toks);
        for ($i = 0; $i < $n; $i++) {
            if ($toks[$i]->kind === TokenKind::Identifier) {
                $k = self::key($toks, $i, $n);
                if ($k !== '') {
                    $out[$k] = true;
                }
            }
        }
        return $out;
    }

    /**
     * The unit source for roots `$roots`: every unit the closure reaches, minus the global
     * functions / classes the program defines itself (`$own`). '' when nothing is reached.
     * @param array<string, bool> $roots
     * @param array<string, bool> $own lowercased names the program declares
     * A native builtin ({@see Lower::BUILTIN_SET}) is lowered inline, so its stdlib twin is not a demand.
     * @param array<string, bool> $taken out: `f:name` / `c:name` (namespace-qualified, lowercased) per unit taken
     */
    public function source(array $roots, array $own, array &$taken): string
    {
        /** @var array<int, bool> $in */
        $in = [];
        /** @var string[] $work */
        $work = \array_keys($roots);
        /** @var array<string, bool> $seen */
        $seen = $roots;
        while (\count($work) > 0) {
            $n = (string)\array_pop($work);
            if (!isset($this->byName[$n])) {
                continue;
            }
            foreach ($this->byName[$n] as $u) {
                if (isset($in[$u]) || ($this->ns[$u] === '' && (isset($own[$this->name[$u]])
                    || ($this->kind[$u] === 'f' && isset(Lower::BUILTIN_SET[$this->name[$u]]))))) {
                    continue;
                }
                $in[$u] = true;
                foreach ($this->deps[$u] as $d) {
                    if (!isset($seen[$d])) {
                        $seen[$d] = true;
                        $work[] = $d;
                    }
                }
            }
        }
        if (\count($in) === 0) {
            return '';
        }
        \ksort($in);
        /** @var array<string, string> $blocks namespace + file → text */
        $blocks = [];
        foreach ($in as $u => $_) {
            $key = $this->ns[$u] . "\0" . (string)$this->file[$u];
            if (!isset($blocks[$key])) {
                $blocks[$key] = $this->uses[$this->file[$u]];
            }
            $blocks[$key] .= $this->text[$u] . "\n";
            if ($this->kind[$u] !== 'k') {
                $taken[$this->kind[$u] . ':' . ($this->ns[$u] === '' ? '' : \strtolower($this->ns[$u]) . '\\') . $this->name[$u]] = true;
            }
        }
        $out = "<?php\n";
        foreach ($blocks as $key => $body) {
            $ns = \substr($key, 0, (int)\strpos($key, "\0"));
            $out .= 'namespace ' . $ns . ($ns === '' ? '' : ' ') . "{\n" . $body . "}\n";
        }
        return $out;
    }

    /** No unit yet declares `$name` of `$kind` in namespace `$ns`: the first file read wins (stdlib before prelude/native). */
    private function fresh(string $ns, string $name, string $kind): bool
    {
        foreach ($this->byName[($kind === 'k' ? 'r:' : 'f:') . $name] ?? [] as $u) {
            if ($this->ns[$u] === $ns && $this->kind[$u] === $kind) {
                return false;
            }
        }
        return true;
    }

    private function index(string $src): void
    {
        try {
            $toks = (new Lexer())->scan($src);
        } catch (\Throwable $e) {
            return;
        }
        $lines = \explode("\n", $src);
        $fileId = \count($this->uses);
        $this->uses[] = '';
        $ns = '';
        $n = \count($toks);
        $depth = 0;
        $start = -1;
        $startLine = 0;
        $kind = '';
        $name = '';
        /** @var array<string, bool> $deps */
        $deps = [];
        $prevEnd = 0;
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            $k = $t->kind;
            if ($k === TokenKind::OpenTag) {
                $prevEnd = $t->line;
                continue;
            }
            if ($k === TokenKind::Eof || $k === TokenKind::InlineHtml || $k === TokenKind::CloseTag) {
                continue;
            }
            if ($depth === 0 && $start < 0) {
                if ($k === TokenKind::DocComment) {
                    continue;
                }
                $start = $i;
                $startLine = $prevEnd + 1;
                $kind = '';
                $name = '';
                $deps = [];
            }
            if ($kind === '' && $depth === 0) {
                $lw = $k === TokenKind::Keyword ? \strtolower($t->lexeme) : '';
                if ($lw === 'function' && $i + 1 < $n && $toks[$i + 1]->kind === TokenKind::Identifier) {
                    $kind = 'f';
                    $name = \strtolower($toks[$i + 1]->lexeme);
                } elseif (($lw === 'class' || $lw === 'interface' || $lw === 'trait' || $lw === 'enum') && $i + 1 < $n) {
                    $kind = 'c';
                    $name = \strtolower($toks[$i + 1]->lexeme);
                } elseif ($lw === 'const' && $i + 1 < $n) {
                    $kind = 'k';
                    $name = \strtolower($toks[$i + 1]->lexeme);
                } elseif ($lw === 'use') {
                    $kind = 'u';
                } elseif ($lw === 'namespace') {
                    $kind = 'n';
                    $nsName = '';
                    for ($j = $i + 1; $j < $n && $toks[$j]->kind !== TokenKind::Semicolon && $toks[$j]->kind !== TokenKind::OpenBrace; $j++) {
                        $nsName .= $toks[$j]->lexeme;
                    }
                    $ns = $nsName;
                }
            }
            if ($k === TokenKind::Identifier) {
                $dk = self::key($toks, $i, $n);
                if ($dk !== '') {
                    $deps[$dk] = true;
                }
            }
            $end = false;
            if ($k === TokenKind::OpenBrace) {
                $depth++;
            } elseif ($k === TokenKind::CloseBrace) {
                $depth--;
                $end = $depth === 0 && $kind !== 'u' && $kind !== 'k';
            } elseif ($k === TokenKind::Semicolon && $depth === 0) {
                $end = true;
            }
            if (!$end) {
                continue;
            }
            $endLine = $t->line;
            $text = \implode("\n", \array_slice($lines, $startLine - 1, $endLine - $startLine + 1));
            if ($kind === 'u') {
                $this->uses[$fileId] .= $text . "\n";
            } elseif (($kind === 'f' || $kind === 'c' || $kind === 'k') && $this->fresh($ns, $name, $kind)) {
                $u = \count($this->name);
                $this->ns[] = $ns;
                $this->name[] = $name;
                $this->kind[] = $kind;
                $this->text[] = $text;
                $this->deps[] = \array_keys($deps);
                $this->file[] = $fileId;
                if ($kind !== 'k') {
                    $this->byName['f:' . $name][] = $u;
                }
                if ($kind !== 'f') {
                    $this->byName['r:' . $name][] = $u;
                }
            }
            $prevEnd = $endLine;
            $start = -1;
        }
    }
}
