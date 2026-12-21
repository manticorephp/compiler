<?php

namespace Compile\Native;

/**
 * Every function encoded once, in layout order: the text section's bytes, each function's offset and size,
 * the relocations (offsets from the section start) and the `loc` / `cfi` marks. Both object writers, the
 * DWARF and unwind builders and the crash table read it. {@see Program::link} streams each function in as it is
 * selected ({@see add}), so a program's machine code never sits in memory as `Inst` objects all at once.
 */
final class Text
{
    public string $bytes = '';
    /** @var array<string, int> symbol → offset */
    public array $off = [];
    /** @var array<string, int> symbol → size in bytes */
    public array $size = [];
    /**
     * The relocations as two parallel lists (one `Reloc` object each was the self-compile's 10 M relocations at ~70 bytes
     * apiece): the offset from the start of the section with the encoder's type above it (`off | type << TYPE_SHIFT`),
     * and the target symbol.
     * @var list<int>
     */
    public array $relocAt = [];
    /** @var list<string> */
    public array $relocSym = [];
    public const TYPE_SHIFT = 40;
    public const OFF_MASK = (1 << 40) - 1;

    /** `$v`'s low 32 bits, little-endian: pack('V') without its format parse (~7x cheaper per relocation) */
    public static function le32(int $v): string
    {
        return \chr($v & 0xFF) . \chr(($v >> 8) & 0xFF) . \chr(($v >> 16) & 0xFF) . \chr(($v >> 24) & 0xFF);
    }

    /** `$v` as 8 little-endian bytes: pack('P') */
    public static function le64(int $v): string
    {
        return self::le32($v) . self::le32($v >> 32);
    }
    /**
     * symbol → its `loc` / `cfi` marks: byte offsets from the function start, and the marks, interned (2.3 M marks of
     * the self-compile, each an `[offset, Inst]` pair with its own `Inst`, were half a gigabyte).
     * @var array<string, list<int>>
     */
    public array $markOff = [];
    /** @var array<string, list<Inst>> */
    public array $markIn = [];
    /** @var array<string, Inst> mark key → the shared mark */
    private array $intern = [];
    /**
     * @var array<string, string> relocation target → the one string kept for it: each function decodes its own copies of
     * the symbols it names, and its relocations would keep them for the whole link
     */
    private array $syms = [];
    /** machine instructions added (labels and marks excluded) */
    public int $insts = 0;
    private ?CodeEncoder $enc = null;

    /** @param array<string, Inst[]> $functions */
    public static function encode(array $functions): self
    {
        $t = new self();
        foreach ($functions as $name => $insts) {
            $t->add((string)$name, InstList::of($insts));
        }
        return $t;
    }

    /** Append function `$name`'s machine code. */
    public function add(string $name, InstList $insts): void
    {
        $this->put($name, $this->piece($name, $insts));
    }

    /**
     * Function `$name`'s machine code encoded, for {@see put} to place later: `Program::link` encodes a function as soon
     * as it is selected, so its instructions are garbage at once.
     */
    public function piece(string $name, InstList $insts): CodePiece
    {
        $enc = $this->enc ??= Target::encoder();
        try {
            $code = $enc->encode($insts);
        } catch (\LogicException $e) {
            throw new \LogicException($e->getMessage() . ' (in function `' . $name . '`)');
        }
        $n = 0;
        $c = $insts->count();
        for ($i = 0; $i < $c; $i++) {
            $n += $insts->emitsNothing($i) ? 0 : 1;
        }
        /** @var list<Inst> $mi */
        $mi = [];
        foreach ($enc->markIn() as $in) {
            $k = $in->op . "\x1f" . \implode(',', $in->r) . "\x1f" . (string)$in->imm . "\x1f" . $in->sym;
            if (!isset($this->intern[$k])) {
                $this->intern[$k] = $in;
            }
            $mi[] = $this->intern[$k];
        }
        /** @var list<string> $rs */
        $rs = [];
        foreach ($enc->relocSym() as $s) {
            $rs[] = $this->syms[$s] ??= $s;
        }
        /** @var list<int> $ra */
        $ra = [];
        $types = $enc->relocType();
        foreach ($enc->relocOff() as $i => $o) {
            $ra[] = $o | ($types[$i] << self::TYPE_SHIFT);
        }
        return new CodePiece($code, $ra, $rs, $enc->markOff(), $mi, $n);
    }
    /** A piece a `-j` worker encoded ({@see CodePiece::wire}), its symbols and marks interned as {@see piece} does. */
    public function fromWire(string $s): CodePiece
    {
        $f = Wire::unpack($s);
        /** @var list<int> $ra */
        $ra = [];
        if ($f[1] !== '') {
            foreach (\explode(',', $f[1]) as $v) {
                $ra[] = (int)$v;
            }
        }
        /** @var list<string> $rs */
        $rs = [];
        if ($f[2] !== '') {
            foreach (\explode("\x1b", $f[2]) as $sym) {
                $rs[] = $this->syms[$sym] ??= $sym;
            }
        }
        /** @var list<int> $mo */
        $mo = [];
        if ($f[3] !== '') {
            foreach (\explode(',', $f[3]) as $v) {
                $mo[] = (int)$v;
            }
        }
        /** @var list<Inst> $mi */
        $mi = [];
        if ($f[4] !== '') {
            foreach (\explode("\x1b", $f[4]) as $k) {
                if (!isset($this->intern[$k])) {
                    $x = \explode("\x1f", $k, 4);
                    /** @var list<int> $r */
                    $r = [];
                    if ($x[1] !== '') {
                        foreach (\explode(',', $x[1]) as $v) {
                            $r[] = (int)$v;
                        }
                    }
                    $this->intern[$k] = new Inst($x[0], $r, (int)$x[2], $x[3]);
                }
                $mi[] = $this->intern[$k];
            }
        }
        return new CodePiece($f[0], $ra, $rs, $mo, $mi, (int)$f[5]);
    }

    /**
     * Function `$name` of another object as an index entry only (docs/design/native/object-chunks.md): its size and
     * marks at the next offset, no bytes, no relocations — what the crash table of the program object reads of
     * every function of the program. `$marks` = {@see CodePiece::wire}'s mark fields (`markOff` list, `markIn` keys).
     */
    public function index(string $name, int $size, string $markOff, string $markIn): void
    {
        $at = $this->end;
        $this->off[$name] = $at;
        $this->size[$name] = $size;
        $this->end += $size;
        if ($markOff === '') {
            return;
        }
        $piece = $this->fromWire(Wire::pack(['', '', '', $markOff, $markIn, '0']));
        $this->markOff[$name] = $piece->markOff;
        $this->markIn[$name] = $piece->markIn;
    }

    /** {@see index}'s next offset */
    private int $end = 0;

    /** Every function of `$t` as index entries ({@see index}), in its order. */
    public function indexAll(self $t): void
    {
        foreach ($t->off as $name => $_) {
            $name = (string)$name;
            $this->off[$name] = $this->end;
            $this->size[$name] = $t->size[$name];
            $this->end += $t->size[$name];
            if (isset($t->markOff[$name])) {
                $this->markOff[$name] = $t->markOff[$name];
                $this->markIn[$name] = $t->markIn[$name];
            }
        }
    }

    /**
     * Folded functions (identical code folding): symbol → the offset of an earlier function whose machine code and
     * relocations are identical (a reference to the function itself counts as one to that function). No bytes, no
     * relocations, no marks of its own: the object writers define it as a second symbol at that offset; the unwind,
     * DWARF and crash-table builders see the body once, under the first name. Nothing observes a code address but a
     * call: closures compare as objects, reflection and PHP traces name functions through data the code itself
     * stores, so a folded copy stores the same. NBE_OFF=icf keeps every copy.
     * @var array<string, int>
     */
    public array $alias = [];
    /** @var array<string, string> code + relocation digest → the first function with it */
    private array $folds = [];

    /**
     * Every function symbol with its offset: the bodies and the folded copies ({@see $alias}).
     * @return array<string, int>
     */
    public function symbols(): array
    {
        return $this->off + $this->alias;
    }

    /** Append function `$name`'s encoded machine code (or fold it into an identical one, {@see $alias}). */
    public function put(string $name, CodePiece $c): void
    {
        if ($name !== 'main' && $c->bytes !== '' && !isset(Optimize::$off['icf'])) {
            $rs = '';
            foreach ($c->relocSym as $s) {
                $rs .= ($s === $name ? '' : $s) . "\x1f";
            }
            $k = \sha1($c->bytes . "\x1e" . \implode(',', $c->relocAt) . "\x1e" . $rs, true);
            $first = $this->folds[$k] ?? null;
            if ($first !== null) {
                $this->alias[$name] = $this->off[$first];
                $this->size[$name] = $this->size[$first];
                return;
            }
            $this->folds[$k] = $name;
        }
        $at = \strlen($this->bytes);
        $this->off[$name] = $at;
        $this->size[$name] = \strlen($c->bytes);
        foreach ($c->relocAt as $i => $o) {
            $this->relocAt[] = $at + $o;
            $this->relocSym[] = $c->relocSym[$i];
        }
        if ($c->markOff !== []) {
            $this->markOff[$name] = $c->markOff;
            $this->markIn[$name] = $c->markIn;
        }
        $this->bytes .= $c->bytes;
        $this->insts += $c->insts;
    }
}
