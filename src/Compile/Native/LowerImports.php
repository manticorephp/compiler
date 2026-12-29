<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\Block;
use Compile\Mir\Call;
use Compile\Mir\FunctionDef;
use Compile\Mir\Instanceof_;
use Compile\Mir\MethodCall_;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\Param;
use Compile\Mir\Spread_;
use Compile\Mir\StaticCall_;
use Compile\Mir\Type;

/**
 * A library's bodies ({@see NativeLib}): everything that is not the library's own is reached through an import, and what
 * depends on the whole program's classes is refused (or is an import too: the program that links the library answers).
 */
trait LowerImports
{
    /** Node kinds a library function may hold; one missing here is refused, not miscompiled. */
    private const LIBRARY_NODES = [
        Node::KIND_INT_CONST => true, Node::KIND_FLOAT_CONST => true, Node::KIND_STRING_CONST => true, Node::KIND_BOOL_CONST => true,
        Node::KIND_NULL_CONST => true, Node::KIND_LOAD_LOCAL => true, Node::KIND_STORE_LOCAL => true, Node::KIND_ADD => true,
        Node::KIND_SUB => true, Node::KIND_MUL => true, Node::KIND_DIV => true, Node::KIND_MOD => true, Node::KIND_NEG => true,
        Node::KIND_NOT => true, Node::KIND_BITOP => true, Node::KIND_BITNOT => true, Node::KIND_CONCAT => true, Node::KIND_CMP => true,
        Node::KIND_SPACESHIP => true, Node::KIND_INCDEC => true, Node::KIND_TERNARY => true, Node::KIND_CAST => true,
        Node::KIND_INSTANCEOF => true, Node::KIND_NULLCOALESCE => true, Node::KIND_STATIC_LOCAL_DECL => true, Node::KIND_ISSET => true,
        Node::KIND_UNSET => true, Node::KIND_REF_ALIAS => true, Node::KIND_REF_BIND => true, Node::KIND_REF_ADDR => true,
        Node::KIND_REF_CELL => true, Node::KIND_GOTO => true, Node::KIND_LABEL => true, Node::KIND_THROW => true,
        Node::KIND_TRY_CATCH => true, Node::KIND_ECHO => true, Node::KIND_RETURN => true, Node::KIND_CALL => true, Node::KIND_IF => true,
        Node::KIND_WHILE => true, Node::KIND_FOR => true, Node::KIND_DOWHILE => true, Node::KIND_SWITCH => true, Node::KIND_MATCH => true,
        Node::KIND_FOREACH => true, Node::KIND_BREAK => true, Node::KIND_CONTINUE => true, Node::KIND_SPREAD => true,
        Node::KIND_ARRAY_LIT => true, Node::KIND_ARRAY_ACCESS => true, Node::KIND_STORE_ELEMENT => true, Node::KIND_NEW_OBJ => true,
        Node::KIND_METHOD_CALL => true, Node::KIND_STATIC_CALL => true, Node::KIND_BLOCK => true, Node::KIND_MEMORY_OP => true,
        Node::KIND_CAUGHT_VALUE => true, Node::KIND_BOX => true,
    ];

    /** What the refusal calls a node kind the list above lacks. */
    private const LIBRARY_REFUSED = [
        Node::KIND_CLOSURE => 'a closure', Node::KIND_INVOKE => 'a call of a closure or callable', Node::KIND_YIELD => 'a generator',
        Node::KIND_NEW_DYN_OBJ => 'new of a class named at run time', Node::KIND_CLONE => 'clone',
        Node::KIND_PROPERTY_ACCESS => 'a property read', Node::KIND_STORE_PROPERTY => 'a property write',
        Node::KIND_DYN_PROP => 'a property named at run time', Node::KIND_STORE_DYN_PROP => 'a property named at run time',
        Node::KIND_STATIC_PROP => 'a static property', Node::KIND_STORE_STATIC_PROP => 'a static property',
        Node::KIND_CLASS_NAME => '$object::class',
    ];

    /** The per-program functions a library may call: the program linking it generates them ({@see linkLibraries}). */
    private const LIBRARY_NEEDS = [CellRuntime::CNAME => true, CellRuntime::TOSTR => true, CellRuntime::OCMP => true,
        self::CARR => true, self::OVIEW => true, self::HVIEW => true, JsonRuntime::VIEW => true, self::ENAME => true];

    /** @var array<string, string> symbol → function, of every function the library's bodies may call */
    private array $symFn = [];

    public static function isEnum(Type $t): bool
    {
        return self::enumOf($t) !== null;
    }

    /** Is `$fd`'s body one the library's object holds? */
    public static function libraryOwns(FunctionDef $fd): bool
    {
        return isset(NativeLib::$own[$fd->name]) && !isset(self::$cellHelpers[$fd->name]) && !isset(self::$dynHelpers[$fd->name]);
    }

    /** Refuse `$fd` when a library cannot hold it yet: the libraries' phase 3 (classes, closures) and 4 (dynamic features). */
    public function libraryGate(FunctionDef $fd): void
    {
        if ($fd->isGenerator) {
            $this->libraryRefuse($fd->name, 'a generator');
        }
        /** @var Node[] $st */
        $st = [$fd->body];
        while ($st !== []) {
            $n = \array_pop($st);
            if (!isset(self::LIBRARY_NODES[$n->kind])) {
                $this->libraryRefuse($fd->name, self::LIBRARY_REFUSED[$n->kind] ?? $n->kind);
            }
            if ($n instanceof \Compile\Mir\Foreach_ && $n->array->type->kind !== Type::KIND_ARRAY) {
                $this->libraryRefuse($fd->name, 'foreach over a value not known to be an array (' . $n->array->type->toString() . ')');
            }
            if ($n instanceof \Compile\Mir\StaticLocalDecl_ && \str_starts_with($n->cell, '@g_')) {
                $this->libraryRefuse($fd->name, 'a global variable');
            }
            foreach ($n->children() as $c) {
                $st[] = $c;
            }
        }
    }

    private function libraryRefuse(string $fn, string $what): never
    {
        throw new \RuntimeException('function ' . $fn . ': a native library cannot hold ' . $what . ' yet');
    }

    /** What an open set of classes would have to answer in the library itself: a switch over the program's classes. */
    private function closedWorld(string $what): void
    {
        if (NativeLib::$building) {
            $this->libraryRefuse($this->fn, $what);
        }
    }

    /**
     * `$n` as a call of the adapter for `$kind` / `$target` over `$args`; `$types`: the parameter types (null: the argument's).
     * @param Node[] $args
     * @param array<int, ?Param> $params
     */
    private function importCall(string $kind, string $target, array $args, array $params, Type $ret, Node $n): int
    {
        $rec = [$kind, $target, $ret->kind === Type::KIND_UNKNOWN ? '' : NativeLib::hint($ret)];
        /** @var Param[] $ps */
        $ps = [];
        foreach ($args as $i => $a) {
            if ($a instanceof Spread_) {
                $this->libraryRefuse($this->fn, 'a spread argument of ' . $target);
            }
            $p = $params[$i] ?? null;
            $t = $p === null ? $a->type : $p->type;
            if ($t->kind === Type::KIND_UNKNOWN || $t->kind === Type::KIND_NULL) {
                $t = Type::cell();
            }
            $q = new Param('a' . (string)$i, $t, $p !== null && $p->byRef);
            $q->refKept = $p !== null && $p->refKept;
            $q->nullHinted = true;
            $ps[] = $q;
            $rec[] = NativeLib::paramHint($q);
        }
        $name = NativeLib::import($rec);
        $this->callees[$name] = new FunctionDef($name, $ps, $ret->kind === Type::KIND_UNKNOWN ? Type::void() : $ret, new Block([], Type::void()));
        $c = new Call($name, $args, $n->type);
        $c->line = $n->line;
        if ($n instanceof NewObj || $n instanceof MethodCall_ || $n instanceof StaticCall_) {
            $c->ownLive = $n->ownLive;
        }
        return $this->userCall($c);
    }

    private function importNew(NewObj $n): int
    {
        $c = \ltrim($n->class, '\\');
        $ctor = $this->ct->methodFn($n->class, '__construct');
        $ps = $ctor !== '' && isset($this->callees[$ctor]) ? \array_slice($this->callees[$ctor]->params, 1) : [];
        $d = $this->importCall('n', $c, $n->args, self::boundParams($ps), Type::obj($n->class), $n);
        if ($this->ct->isA($n->class, 'Throwable')) {
            // (built by the program's own code: its place is this site)
            $this->call(ObjectRuntime::EXC_SITE, [$d, $this->kInt($this->curLine), $this->fileLit()], '');
        }
        return $d;
    }

    /** `$recv->m(args)`: a class of the stdlib, or a mixed value whose class only the program knows. */
    private function importMethod(MethodCall_ $n): int
    {
        $ps = [];
        if (self::kind($n->object->type) === 'o') {
            $fn = $this->ct->methodFn((string)$n->object->type->class, $n->method);
            $ps = $fn !== '' && isset($this->callees[$fn]) ? \array_slice($this->callees[$fn]->params, 1) : [];
        } elseif (self::kind($n->object->type) !== 'c') {
            $this->libraryRefuse($this->fn, 'a method call on ' . $n->object->type->toString());
        }
        return $this->importCall('m', $n->method, [$n->object, ...$n->args], [null, ...self::boundParams($ps)], $n->type, $n);
    }

    /** `$obj[$key]` (its result held by the site: an element read is a borrow), isset, write, unset on an ArrayAccess. */
    private function importOffset(Node $obj, string $m, ?Node $key, ?Node $value, Type $want): int
    {
        $args = [$obj, $key === null ? new \Compile\Mir\NullConst(Type::null_()) : \Compile\Mir\IntConst::asWritten($key)];
        if ($value !== null) {
            $args[] = $value;
        }
        $ret = $m === 'offsetGet' ? ($want->kind === Type::KIND_UNKNOWN ? Type::cell() : $want) : ($m === 'offsetExists' ? Type::bool_() : Type::void());
        $d = $this->importCall('m', $m, $args, [], $ret, $obj);
        if ($m === 'offsetGet') {
            $k = self::kind($ret);
            if ($k === 'c') {
                $this->holdCellResult($d);
            } elseif ($k === 'o') {
                $this->holdCellResult($this->objCell($d));
            } elseif ($k === 's' || $k === 'a') {
                $this->holdCellResult($this->boxPayload($d, $k === 's' ? MemoryAbi::CELL_TAG_PTR : MemoryAbi::CELL_TAG_ARRAY));
            }
        }
        return $d;
    }

    private function importStatic(StaticCall_ $n): int
    {
        $fn = $this->ct->methodFn($n->class, $n->method);
        if ($fn === '' || !isset($this->callees[$fn]) || self::takesThis($this->callees[$fn])) {
            $this->libraryRefuse($this->fn, 'a call of ' . \ltrim($n->class, '\\') . '::' . $n->method . '()');
        }
        return $this->importCall('s', \ltrim($n->class, '\\') . '::' . $n->method, $n->args, self::boundParams($this->callees[$fn]->params), $n->type, $n);
    }

    /**
     * The parameters whose types the arguments convert to: those before a variadic one.
     * @param Param[] $ps
     * @return Param[]
     */
    private static function boundParams(array $ps): array
    {
        /** @var Param[] $out */
        $out = [];
        foreach ($ps as $p) {
            if ($p->variadic) {
                break;
            }
            $out[] = $p;
        }
        return $out;
    }

    private function importInstanceOf(Instanceof_ $n): int
    {
        return $this->importCall('i', \ltrim($n->class, '\\'), [$n->operand], [], Type::bool_(), $n);
    }

    /** A catch's class test: the program linking the library knows which of its classes extend `$types`. @param string[] $types */
    private function importCatch(array $types, int $exc, LirBlock $yes, LirBlock $no): void
    {
        /** @var string[] $names */
        $names = [];
        foreach ($types as $t) {
            $names[] = \ltrim($t, '\\');
        }
        $name = NativeLib::import(['i', \implode('|', $names), 'bool', '?\\Throwable']);
        $this->emit(new LirOp('cbr', -1, [$this->call(self::symbol($name), [$exc], 'i')], 0, true, '', 'ne', $yes->id, $no->id));
    }

    /** The calls of `$lf` that leave the library, renamed to their adapters; refuses what no other object can answer. */
    public function importCalls(LirFunc $lf): void
    {
        if ($this->symFn === []) {
            foreach ($this->callees as $name => $_) {
                $this->symFn[self::symbol((string)$name)] = (string)$name;
            }
        }
        foreach ($lf->blocks as $b) {
            foreach ($b->ops as $i => $op) {
                if ($op->op === 'calli') {
                    $this->libraryRefuse($lf->name, 'an indirect call');
                }
                if ($op->op === 'adr' && \str_starts_with($op->sym, 'php_')) {
                    $this->libraryRefuse($lf->name, 'the address of a function');
                }
                if ($op->op !== 'call') {
                    continue;
                }
                if (isset(self::LIBRARY_NEEDS[$op->sym])) {
                    NativeLib::$needs[$op->sym] = true;
                    continue;
                }
                if (!\str_starts_with($op->sym, 'php_')) {
                    if (\str_starts_with($op->sym, 'nrt_') && !\str_starts_with($op->sym, 'nrt_raise')) {
                        $this->libraryRefuse($lf->name, 'what calls ' . $op->sym);
                    }
                    continue;
                }
                $to = $this->importSym($lf->name, $op->sym);
                if ($to !== $op->sym) {
                    $b->ops[$i] = (new LirOp('call', $op->dst, $op->srcs, $op->imm, $op->hasImm, $to, $op->cond, $op->t1, $op->t2))->at($op);
                }
            }
        }
    }

    private function importSym(string $from, string $sym): string
    {
        if (\str_starts_with($sym, self::symbol(NativeLib::PREFIX)) || $sym === self::symbol('__mc_finally_chain')) {
            return $sym;
        }
        $fn = $this->symFn[$sym] ?? '';
        $fd = $fn === '' ? null : $this->callees[$fn];
        if ($fd === null) {
            $this->libraryRefuse($from, 'a call of ' . $sym);
        }
        if (self::libraryOwns($fd)) {
            return $sym;
        }
        $sp = self::$cellHelpers[$fn] ?? null;
        if ($sp !== null) {
            $kind = ['g' => 'g', 'x' => 'x', 'n' => 'u', 'o' => 'o', 'c' => 'c'][$sp->kind] ?? '';
            if ($kind === '') {
                $this->libraryRefuse($from, 'a property or method of a mixed value');
            }
            $rec = [$kind, ''];
        } else {
            $base = \explode('$mono$', $fn)[0];
            $cut = \strlen($base) > 1 ? \strpos($base, '__', 1) : false;
            if (\str_contains($base, '$') || $fd->usesFuncArgs || $fd->returnsByRef || $fd->isGenerator
                || ($cut !== false && $cut > 0 && $this->ct->has(\substr($base, 0, $cut)))) {
                $this->libraryRefuse($from, 'a call of ' . $base . '()');
            }
            $rec = ['f', \ltrim($base, '\\')];
        }
        $rec[] = NativeLib::hint($fd->returnType);
        foreach ($fd->params as $p) {
            $rec[] = NativeLib::paramHint($p);
        }
        return self::symbol(NativeLib::import($rec));
    }

    /**
     * The library's data: what its functions name, transitively, of the literals and static cells this compile made
     * (`$rt`'s data and the exit marker are the program's). Refuses a table over the program's classes or functions.
     * @param LirFunc[] $lirs
     */
    public function libraryData(array $lirs, Runtime $rt): void
    {
        if ($this->cellStrInits !== []) {
            throw new \RuntimeException('a native library cannot hold a static variable that starts as a string in a mixed slot yet');
        }
        foreach ($this->raiseUsed as $c => $_) {
            NativeLib::$raises[(string)$c . '|'] = true;
        }
        foreach ($this->raisePartsUsed as $cs => $_) {
            NativeLib::$raises[(string)$cs] = true;
        }
        /** @var array<string, bool> $keep */
        $keep = [];
        foreach ($lirs as $f) {
            foreach (Skel::ops($f) as $op) {
                if ($op->op === 'adr') {
                    $keep[$op->sym] = true;
                }
            }
        }
        $work = \array_keys($keep);
        while ($work !== []) {
            $s = (string)\array_pop($work);
            if (!isset($this->data[$s]) && !isset($this->ptrData[$s]) && !isset($this->rwData[$s])) {
                continue;
            }
            if ($s === Runtime::EXIT_OBJ || $s === Runtime::EXIT_CODE || $s === Runtime::NULL_STR) {
                // (told by its address: one in the whole program)
                unset($keep[$s]);
                continue;
            }
            if (\str_starts_with($s, 'nrt_') && !\str_starts_with($s, 'nrt_g_')) {
                throw new \RuntimeException('a native library cannot hold a table over the program\'s classes yet (' . $s . ')');
            }
            foreach ($this->relocs[$s] ?? [] as $to) {
                if (!isset($keep[$to])) {
                    $keep[$to] = true;
                    $work[] = $to;
                }
            }
        }
        $this->data = \array_intersect_key($this->data, $keep);
        $this->ptrData = \array_intersect_key($this->ptrData, $keep);
        $this->rwData = \array_intersect_key($this->rwData, $keep);
        $this->relocs = \array_intersect_key($this->relocs, $this->rwData + $this->ptrData);
    }

    /** What the linked libraries call of this program: raise helpers, per-program functions, the exit marker. */
    public function linkLibraries(Runtime $rt): void
    {
        foreach (NativeLib::$raises as $cs => $_) {
            [$c, $shape] = \explode('|', (string)$cs, 2);
            $this->raiseUsed[$c] = true;
            $this->usedClasses[$c] = true;
            if ($shape !== '') {
                $this->raisePartsUsed[$c . '|' . $shape] = true;
            }
            $rt->needsCname = $rt->needsCname || \str_contains($shape, 'n');
        }
        foreach (NativeLib::$needs as $s => $_) {
            $s = (string)$s;
            if ($s === CellRuntime::CNAME) {
                $rt->needsCname = true;
            } elseif ($s === CellRuntime::TOSTR) {
                $rt->needsTostr = true;
            } elseif ($s === CellRuntime::OCMP) {
                $rt->needsOcmp = true;
            } else {
                $this->late[$s] = true;
                // (the cell view of an object is the object view's)
                $this->late[self::OVIEW] = true;
            }
        }
        $rt->exitUsed = true;
        $this->exitData();
        $this->data[Runtime::NULL_STR] = Runtime::literal('');
    }
}
