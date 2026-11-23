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
    /** Append function `$name`'s encoded machine code. */
    public function put(string $name, CodePiece $c): void
    {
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
