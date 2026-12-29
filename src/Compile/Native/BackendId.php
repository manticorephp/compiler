<?php

namespace Compile\Native;

/**
 * The identity of this compiler's code generation, which selects the compile cache's directory
 * (docs/design/native/cache.md §5): a digest of the machine code everything from {@see Program::link} on runs, taken
 * when the native backend compiled this compiler and written over {@see $code}'s placeholder. Not a hash of the
 * sources: a compiler whose backend was miscompiled holds other machine code than a good one built from the same
 * sources, so neither reads the other's entries.
 */
final class BackendId
{
    /** The digest; still 40 `@` in a compiler LLVM built (it has no id: {@see PartCache::open} takes the binary's) */
    public static string $code = '@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@';

    /** What turns lowered LIR into cached entries, and calls everything that takes part in it */
    private const ROOTS = ['Compile\Native\Program__link', 'Compile\Native\Program__emitObjects'];
    /** Holds the static initialisers: its own code counts, what it calls is the whole compiler */
    private const MAIN = 'php___main';
    /**
     * The program's name and reflection tables (`nrt_ctab*`, `nrt_mrow_*`, `nrt_rm*`): they name every function of the
     * compiler, and only a call by a run-time name or reflection reads them, which nothing after lowering does.
     */
    private const BY_NAME = '/^nrt_(ctab|mrow_|rm)/';

    /**
     * The data symbol of the placeholder when the program being linked is this compiler, else ''
     * @param array<string, string> $data
     */
    public static function slot(array $data): string
    {
        // (built, not spelled: the running compiler's own literal holds its digest)
        $mark = \str_repeat('@', 40);
        $sym = 's' . \substr(\sha1($mark), 0, 16);
        return isset($data[$sym]) && $data[$sym] === Runtime::literal($mark) ? $sym : '';
    }

    /** One function's part of the digest, then what its code references: `sha1 \x1b symbol \x1b …`. `$wire`: {@see CodePiece::wire}. */
    public static function sum(string $wire): string
    {
        $w = Wire::unpack($wire);
        // code, relocation places, their symbols; not the debug marks (an edit that moves lines generates the same code)
        return \sha1(Wire::pack([$w[0], $w[1], $w[2]])) . "\x1b" . \implode("\x1b", \array_unique(\explode("\x1b", $w[2])));
    }

    /**
     * The digest over the functions and data reachable from {@see ROOTS}, '' when a root is not in the program.
     * A symbol that is neither (libc, the crash table) counts by name.
     */
    public static function digest(Program $p): string
    {
        /** @var array<string, string> $seen symbol → its part */
        $seen = [];
        /** @var list<string> $work */
        $work = [];
        foreach (self::ROOTS as $r) {
            $r = Lower::symbol($r);
            if (Program::codeSum($r) === '') {
                return '';
            }
            $work[] = $r;
        }
        $fns = 0;
        while ($work !== []) {
            $sym = (string)\array_pop($work);
            if (isset($seen[$sym])) {
                continue;
            }
            $s = Program::codeSum($sym);
            if ($s !== '') {
                $seen[$sym] = \substr($s, 0, 40);
                $fns++;
                foreach (\explode("\x1b", \substr($s, 41)) as $to) {
                    if ($to !== '' && !isset($seen[$to])) {
                        $work[] = $to;
                    }
                }
                continue;
            }
            $seen[$sym] = self::dataPart($sym, $p);
            if (\preg_match(self::BY_NAME, $sym) === 1) {
                continue;
            }
            foreach ($p->relocs[$sym] ?? [] as $to) {
                if (!isset($seen[$to])) {
                    $work[] = $to;
                }
            }
        }
        $out = '';
        $s = Program::codeSum(self::MAIN);
        if ($s !== '' && !isset($seen[self::MAIN])) {
            $out = \substr($s, 0, 40);
            foreach (\explode("\x1b", \substr($s, 41)) as $to) {
                $out .= Program::codeSum($to) !== '' ? '' : self::dataPart($to, $p);
            }
        }
        \ksort($seen, \SORT_STRING);
        foreach ($seen as $sym => $part) {
            $out .= (string)$sym . "\x1f" . $part . "\n";
        }
        $id = \sha1($out);
        \Compile\Stats::line('native backend id ' . $id . ': ' . (string)$fns . ' functions, ' . (string)(\count($seen) - $fns) . ' other symbols');
        $tr = (string)\getenv('NBE_CACHE_TRACE');
        if ($tr !== '') {
            \file_put_contents($tr . '/backend-id', $out);
        }
        return $id;
    }

    private static function dataPart(string $sym, Program $p): string
    {
        if (\preg_match(self::BY_NAME, $sym) === 1) {
            return '';
        }
        $b = $p->data[$sym] ?? $p->ptrData[$sym] ?? $p->rwData[$sym] ?? null;
        if ($b === null) {
            return (string)($p->bss[$sym] ?? '?');
        }
        foreach ($p->relocs[$sym] ?? [] as $at => $to) {
            $b .= "\x1f" . (string)$at . ':' . $to;
        }
        return \sha1($b);
    }
}
