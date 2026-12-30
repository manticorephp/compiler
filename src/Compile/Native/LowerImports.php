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
        Node::KIND_CAUGHT_VALUE => true, Node::KIND_BOX => true, Node::KIND_CLOSURE => true, Node::KIND_INVOKE => true,
        Node::KIND_CLONE => true, Node::KIND_PROPERTY_ACCESS => true, Node::KIND_STORE_PROPERTY => true, Node::KIND_STATIC_PROP => true,
        Node::KIND_STORE_STATIC_PROP => true, Node::KIND_CLASS_NAME => true, Node::KIND_DYN_PROP => true, Node::KIND_STORE_DYN_PROP => true,
        Node::KIND_NEW_DYN_OBJ => true,
    ];

    /** What the refusal calls a node kind the list above lacks. */
    private const LIBRARY_REFUSED = [
        Node::KIND_YIELD => 'a generator',
    ];

    /** The per-program functions a library may call: the program linking it generates them ({@see linkLibraries}). */
    private const LIBRARY_NEEDS = [CellRuntime::CNAME => true, CellRuntime::TOSTR => true, CellRuntime::OCMP => true,
        self::CARR => true, self::OVIEW => true, self::HVIEW => true, JsonRuntime::VIEW => true, self::ENAME => true,
        self::TOBAG => true];

    /** What only the whole program can answer: its classes, their members, its functions. */
    private const PROGRAM_FNS = ['is_a' => true, 'is_subclass_of' => true, 'method_exists' => true, 'property_exists' => true, 'class_exists' => true,
        'enum_exists' => true, 'interface_exists' => true, 'trait_exists' => true, '__mir_fn_exists' => true, 'is_callable' => true,
        'get_object_vars' => true, 'get_class_methods' => true, 'get_parent_class' => true, 'class_alias' => true];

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

    /** Refuse `$fd` when a library cannot hold it yet (dynamic features). */
    public function libraryGate(FunctionDef $fd): void
    {
        if ($fd->isGenerator) {
            $this->libraryRefuse($fd->name, 'a generator');
        }
        if ($fd->usesFuncArgs) {
            $this->libraryRefuse($fd->name, 'func_get_args()');
        }
        /** @var Node[] $st */
        $st = [$fd->body];
        while ($st !== []) {
            $n = \array_pop($st);
            if (!isset(self::LIBRARY_NODES[$n->kind])) {
                $this->libraryRefuse($fd->name, self::LIBRARY_REFUSED[$n->kind] ?? $n->kind);
            }
            if ($n instanceof \Compile\Mir\Foreach_ && $n->byRef && self::kind($n->array->type) === 'o') {
                $this->libraryRefuse($fd->name, 'foreach by reference over ' . $n->array->type->toString());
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
    private function importCall(string $kind, string $target, array $args, array $params, Type $ret, Node $n, string $scope = ''): int
    {
        // (an object of one of several classes: no source spells the bare object)
        $union = $ret->kind === Type::KIND_UNION;
        $ret = $union ? Type::cell() : $ret;
        $rec = [$kind, $target, $ret->kind === Type::KIND_UNKNOWN ? '' : NativeLib::hint($ret)];
        /** @var Param[] $ps */
        $ps = [];
        foreach ($args as $i => $a) {
            if ($a instanceof Spread_) {
                $this->libraryRefuse($this->fn, 'a spread argument of ' . $target);
            }
            $p = $params[$i] ?? null;
            // the front end packed what goes to a variadic parameter
            $rest = $n instanceof MethodCall_ ? $n->packedFixed >= 0 && $i === $n->packedFixed + 1 : $p !== null && $p->variadic;
            if ($rest && $p !== null && $p->byRef) {
                $this->libraryRefuse($this->fn, 'arguments by reference to a variadic parameter of ' . $target);
            }
            if ($p !== null && $p->variadic) {
                $p = null;
            }
            $t = $p === null ? $a->type : $p->type;
            if ($t->kind === Type::KIND_UNKNOWN || $t->kind === Type::KIND_NULL || $t->kind === Type::KIND_UNION || Type::isClosureLike($t)) {
                $t = Type::cell();
            }
            $q = new Param('a' . (string)$i, $t, $p !== null && $p->byRef);
            $q->refKept = $p !== null && $p->refKept;
            $q->nullHinted = true;
            $ps[] = $q;
            $rec[] = ($rest ? '...' : '') . NativeLib::paramHint($q);
        }
        $name = NativeLib::import($rec, $scope);
        $this->callees[$name] = new FunctionDef($name, $ps, $ret->kind === Type::KIND_UNKNOWN ? Type::void() : $ret, new Block([], Type::void()));
        $c = new Call($name, $args, $union ? $ret : $n->type);
        $c->line = $n->line;
        if ($n instanceof NewObj || $n instanceof MethodCall_ || $n instanceof StaticCall_) {
            $c->ownLive = $n->ownLive;
        }
        $d = $this->userCall($c);
        return $union ? $this->aluK('andi', $d, MemoryAbi::CELL_PAYLOAD_MASK) : $d;
    }

    /** {@see PROGRAM_FNS}, asked from the class scope the call is in. */
    private function importProgramFn(Call $n): int
    {
        if (self::hasSpread($n->args)) {
            $this->libraryRefuse($this->fn, 'a spread argument of ' . $n->function . '()');
        }
        $refs = $n->function === 'is_callable' && \count($n->args) === 3 ? [null, null, new Param('callable_name', $n->args[2]->type, true)] : [];
        return $this->importCall('f', $n->function === '__mir_fn_exists' ? 'function_exists' : $n->function, $n->args, $refs,
            self::kind($n->type) === '' ? Type::bool_() : $n->type, $n, $this->scopeClass());
    }

    private function importNew(NewObj $n): int
    {
        $c = \ltrim($n->class, '\\');
        $ctor = $this->ct->methodFn($n->class, '__construct');
        $ps = $ctor !== '' && isset($this->callees[$ctor]) ? \array_slice($this->callees[$ctor]->params, 1) : [];
        $scope = $ctor !== '' && ($this->ct->classes[$n->class]->methodMeta['__construct']->visibility ?? 'public') !== 'public' ? $this->scopeClass() : '';
        $d = $this->importCall('n', $c, $n->args, self::boundParams($ps), Type::obj($n->class), $n, $scope);
        if ($this->f->file !== '' && $this->ct->isA($n->class, 'Throwable')) {
            // (built by the program's own code: its place is this site; the stdlib's has none)
            $this->call(ObjectRuntime::EXC_SITE, [$d, $this->kInt($this->curLine), $this->fileLit()], '');
        }
        return $d;
    }

    /** The class whose private and protected members the function being lowered sees: a closure's is its enclosing function's. */
    private function scopeClass(): string
    {
        $saved = $this->fn;
        while (\str_starts_with($this->fn, '__closure_') && isset(self::$cloMeta[(int)\substr($this->fn, 10)])) {
            $this->fn = self::$cloMeta[(int)\substr($this->fn, 10)][0];
        }
        $c = $this->fnClass();
        $this->fn = $saved;
        return $c;
    }

    /**
     * The library's own body a call `$class->$method()` runs whatever subclasses the program has: the method is private to
     * the class or final, or the class is. '' when the program must decide.
     */
    private function closedMethod(string $class, string $method): string
    {
        $fn = $this->ct->methodFn($class, $method);
        if ($fn === '' || !isset(NativeLib::$own[$fn]) || isset(NativeLib::$late[$fn])) {
            return '';
        }
        $mm = $this->ct->classes[$this->ct->resolve($class, $method)]->methodMeta[$method] ?? null;
        if ($this->memberDenied($class, $method, true) !== '') {
            return '';
        }
        return isset(NativeLib::$finals[$class]) || ($mm !== null && ($mm->isFinal || ($mm->visibility === 'private' && $this->scopeClass() === $mm->declaringClass))) ? $fn : '';
    }

    /** `$recv->m(args)`: a class of the stdlib, or a value whose class only the program knows. */
    private function importMethod(MethodCall_ $n): int
    {
        $k = self::kind($n->object->type);
        $c = $k === 'o' || self::enumOf($n->object->type) !== null ? \ltrim((string)$n->object->type->class, '\\') : '';
        // (not an object: the program's adapter raises php's Error)
        $self = $c === '' && $k !== 'c' && $k !== 'o' ? new Param('o', Type::cell()) : null;
        $fn = $c === '' ? '' : $this->ct->methodFn($c, $n->method);
        $ps = $fn !== '' && isset($this->callees[$fn]) ? \array_slice($this->callees[$fn]->params, self::takesThis($this->callees[$fn]) ? 1 : 0) : [];
        $vis = $c !== '' && $this->ct->has($c) ? ($this->ct->classes[$c]->methodMeta[$n->method]->visibility ?? '') : '';
        return $this->excSite($n->method, $this->importCall('m', $n->method, [$n->object, ...$n->args], [$self, ...self::boundParams($ps)], $n->type, $n,
            $vis === 'public' ? '' : $this->scopeClass()), $n->type);
    }

    /** `$o(args)` on an object: its `__invoke`. */
    private function importInvoke(\Compile\Mir\Invoke_ $n): int
    {
        $fd = $this->callees[$this->ct->methodFn((string)$n->callee->type->class, '__invoke')] ?? null;
        $args = $n->args;
        $fixed = -1;
        foreach ($fd === null ? [] : \array_slice($fd->params, 1) as $i => $p) {
            // (an `Invoke_`'s arguments are not packed, as a method call's are)
            if ($p->variadic) {
                $rest = \array_slice($args, $i);
                $els = [];
                foreach ($rest as $a) {
                    $els[] = new \Compile\Mir\ArrayElement_(null, $a);
                }
                $args = [...\array_slice($args, 0, $i), new \Compile\Mir\ArrayLit($els, $p->type->kind === Type::KIND_ARRAY ? $p->type : Type::vec($p->type))];
                $fixed = $i;
                break;
            }
        }
        $c = new MethodCall_($n->callee, '__invoke', $args, $n->type);
        $c->packedFixed = $fixed;
        $c->line = $n->line;
        $c->ownLive = $n->ownLive;
        return $this->importMethod($c);
    }

    /** A value already in register `$v` as a node: kind 'o' of type `$t`, or a cell. */
    private function openLocal(int $v, Type $t): \Compile\Mir\LoadLocal
    {
        $nm = "\0ob" . (string)$this->nCellRecv++;
        $this->locals[$nm] = $v;
        $this->localKind[$nm] = self::kind($t);
        return new \Compile\Mir\LoadLocal($nm, $t);
    }

    /** What `$m` of static type `$t` declares it returns: every override's representation; a cell where it declares nothing. */
    private function openRetType(Type $t, string $m): Type
    {
        $c = \ltrim((string)$t->class, '\\');
        $fd = $this->ct->has($c) ? $this->callees[$this->ct->methodFn($c, $m)] ?? null : null;
        $ret = $fd === null ? null : $fd->returnType;
        if ($this->closedMethod($c, $m) === '') {
            foreach ($this->ct->classes as $k => $_) {
                if (\str_contains((string)$k, LibSource::WORLD) && $this->ct->isA((string)$k, $c)) {
                    // (what stands for the program's classes: `$c`'s own body may answer something narrower)
                    $ret = NativeLib::$world[$this->ct->methodFn((string)$k, $m)] ?? $ret;
                    break;
                }
            }
        }
        $r = $ret === null || self::kind($ret) === '' ? null : $ret;
        return match (true) {
            $m === 'rewind' || $m === 'next' || $m === 'offsetSet' || $m === 'offsetUnset' => Type::void(),
            $m === 'valid' || $m === 'offsetExists' => Type::bool_(),
            $m === 'count' => Type::int_(),
            $m === 'getIterator' => $r ?? Type::obj('Traversable'),
            default => $r ?? Type::cell(),
        };
    }

    /** {@see protoCall} on an object any class of the program may be. @param Node[] $args @param array<string, \Compile\Mir\MemoryOp_> $live */
    private function importProto(Type $t, int $recv, string $m, array $args, array $live): int
    {
        $c = new MethodCall_($this->openLocal($recv, $t), $m, $args, $this->openRetType($t, $m));
        $c->line = $this->curLine;
        $c->ownLive = $live;
        $fn = $this->closedMethod(\ltrim((string)$t->class, '\\'), $m);
        return $fn === '' ? $this->importMethod($c) : $this->callMethod($fn, $recv, $args, $live);
    }

    /** The Iterator a `foreach` over cell `$c` drives (+1): over a plain object one of what the loop's class sees of it; null: no object. */
    private function importIter(\Compile\Mir\Foreach_ $fe, int $c): int
    {
        return $this->importCall('it', '', [$this->openLocal($c, Type::cell())], [], Type::obj('Iterator'), $fe, $this->scopeClass());
    }

    /**
     * Must `$obj->$prop` go through the program: anything but a declared slot of a class of this library that the function may
     * touch (a magic or dynamic property, a class of the stdlib, a mixed value)?
     */
    private function openProp(Node $obj, string $prop): bool
    {
        if (!ClassTable::$open || self::enumOf($obj->type) !== null) {
            return false;
        }
        $c = $obj->type->kind === Type::KIND_OBJ ? \ltrim((string)$obj->type->class, '\\') : '';
        if ($c === 'Ffi\\Ptr') {
            return false;
        }
        return !isset(NativeLib::$classes[$c]) || !$this->ct->has($c) || $this->ct->classes[$c]->propertyOffset($prop) < 0
            || !$this->librarySlot($c, $prop) || $this->memberDenied($c, $prop, false) !== '';
    }

    /**
     * An element write (`$store`) or unset through `$obj->prop[$k]…` in a library: into a property that is not the library's own
     * slot by the program; into its own with the object in a local, as the walk of a reference-capable slot wants it. Null: as
     * written (the root is a local, or its object one).
     */
    private function openChain(Node $at, ?\Compile\Mir\StoreElement $store): ?int
    {
        /** @var \Compile\Mir\ArrayAccess_[] $lv innermost level last */
        $lv = [];
        for ($r = $at; $r instanceof \Compile\Mir\ArrayAccess_; $r = $r->array) {
            \array_unshift($lv, $r);
        }
        $dyn = $r instanceof \Compile\Mir\DynProp_;
        if (!$dyn && !($r instanceof \Compile\Mir\PropertyAccess_)) {
            return null;
        }
        if ($dyn || $this->openProp($r->object, $r->property)) {
            $target = $dyn ? '{$a1}' : $r->property;
            $args = $dyn ? [$r->object, $r->name] : [$r->object];
            /** @var Node[] $ks */
            $ks = [];
            foreach ($lv as $l) {
                $ks[] = $l->index;
            }
            if ($store !== null) {
                $ks[] = $store->index;
            }
            foreach ($ks as $k) {
                $append = $k->kind === Node::KIND_NULL_CONST;
                $target .= $append ? '[]' : '[$a' . (string)\count($args) . ']';
                if (!$append) {
                    $args[] = $k;
                }
            }
            if ($store === null) {
                return $this->importCall('pu', $target, $args, [], Type::void(), $at, $this->scopeClass());
            }
            $target .= ' = $a' . (string)\count($args);
            $args[] = $store->value;
            return $this->assignResult($store->value, $this->held($this->importCall('pe', $target, $args, [], Type::cell(), $store, $this->scopeClass()), Type::cell()));
        }
        if ($r->object instanceof \Compile\Mir\LoadLocal) {
            return null;
        }
        $mark = \count($this->tmpV);
        $o = $this->expr($r->object);
        if (!$this->holdIfFresh($r->object, $o)) {
            $this->call(ObjectRuntime::RETAIN, [$o], '');
            $this->pushTmp($o, 'o');
        }
        $in = clone $r;
        $in->object = $this->openLocal($o, $r->object->type);
        foreach ($lv as $l) {
            $l = clone $l;
            $l->array = $in;
            $in = $l;
        }
        $d = 0;
        if ($store === null) {
            $this->unsetStmt(new \Compile\Mir\Unset_([$in], Type::void()));
        } else {
            $s = clone $store;
            $s->array = $in;
            $d = $this->storeElement($s);
        }
        $this->truncTmp($mark);
        $this->objRelease($o);
        return $d;
    }

    /** Is `$c::$prop` a slot a library's class declares (how the program keeps one of the stdlib's is the program's matter)? */
    private function librarySlot(string $c, string $prop): bool
    {
        $m = $this->ct->classes[$c]->propertyMeta[$prop] ?? null;
        return $m !== null && !$m->isStatic && isset(NativeLib::$classes[$m->declaringClass === '' ? $c : $m->declaringClass]);
    }

    /** Is it a slot of $c's own library (an inherited one of another is that library's to state)? */
    private function statedSlot(string $c, string $prop): bool
    {
        $of = $this->ct->classes[$c]->propertyMeta[$prop]->declaringClass ?? '';
        return $this->librarySlot($c, $prop) && NativeLib::$classes[$of === '' ? $c : $of] === NativeLib::$classes[$c];
    }

    /** {@see initCheck} of slot `$c::$prop` in a library: when it holds no value the program answers (its `__get`, php's Error). */
    private function openInitCheck(string $c, string $prop, int $o): void
    {
        $cd = $this->ct->classes[$c];
        $bit = $cd->initMapBit($prop);
        $mask = 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS);
        $cold = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->initedWord($c, $prop, $o), $mask)], 0, true, '', 'eq', $cold->id, $ok->id));
        $saved = $this->enterCold($cold);
        $recv = $this->openLocal($o, Type::obj($c));
        $this->cellDrop($this->importCall('pg', $prop, [$recv], [], Type::cell(), $recv, $this->scopeClass()));
        // (the slot it filled is what the read takes)
        $this->raiseIf('eq', $this->aluK('andi', $this->initedWord($c, $prop, $o), $mask), 0, true, 'Error', 'Typed property ' . \ltrim($cd->display(), '\\') . '::$' . $prop
            . ' must not be accessed before initialization');
        $this->br($ok);
        $this->cur = $saved;
        $this->start($ok);
    }

    /** `$obj->$prop` read by the program (under `??` and isset null when there is none): a borrow, held by the site. */
    private function importProp(\Compile\Mir\PropertyAccess_ $n): int
    {
        $t = $n->type->kind === Type::KIND_UNKNOWN || $n->type->kind === Type::KIND_NULL ? Type::cell() : $n->type;
        $k = self::kind($t);
        if ($this->quietProp && $k !== 'c' && $k !== 's' && $k !== 'o') {
            $this->libraryRefuse($this->fn, 'a `??` over property ' . $n->property . ' of type ' . $t->toString() . ' of a class that is not its own');
        }
        return $this->held($this->importCall($this->quietProp ? 'pq' : 'pg', $n->property, [$n->object], [], $t, $n, $this->scopeClass()), $t);
    }

    private function importPropStore(\Compile\Mir\StoreProperty $n): int
    {
        if ($n->value instanceof \Compile\Mir\RefCell_) {
            $this->libraryRefuse($this->fn, 'a reference stored into property ' . $n->property . ' of a class that is not its own');
        }
        $t = self::kind($n->type) === '' ? Type::cell() : $n->type;
        return $this->held($this->importCall('ps', $n->property, [$n->object, self::under($n->value)], [], $t, $n, $this->scopeClass()), $t);
    }

    /** A counted result `$d` of type `$t` the site holds, for a consumer that takes a borrow. */
    private function held(int $d, Type $t): int
    {
        $k = self::kind($t);
        if ($k === 'c') {
            $this->holdCellResult($d);
        } elseif ($k === 'o') {
            $this->holdCellResult($this->objCell($d));
        } elseif ($k === 's' || $k === 'a') {
            $this->holdCellResult($this->boxPayload($d, $k === 's' ? MemoryAbi::CELL_TAG_PTR : MemoryAbi::CELL_TAG_ARRAY));
        }
        return $d;
    }

    /** `$obj[$key]` (its result held by the site: an element read is a borrow), isset, write, unset on an ArrayAccess. */
    private function importOffset(Node $obj, string $m, ?Node $key, ?Node $value, Type $want): int
    {
        $args = $key === null ? [$obj] : [$obj, \Compile\Mir\IntConst::asWritten($key)];
        if ($value !== null) {
            $args[] = $value;
        }
        $ret = $m === 'offsetGet' ? ($want->kind === Type::KIND_UNKNOWN ? Type::cell() : $want) : ($m === 'offsetExists' ? Type::bool_() : Type::void());
        $d = $this->importCall(['offsetGet' => 'g', 'offsetExists' => 'x', 'offsetSet' => 'o', 'offsetUnset' => 'u'][$m], '', $args, [], $ret, $obj);
        return $m === 'offsetGet' ? $this->held($d, $ret) : $d;
    }

    private function importStatic(StaticCall_ $n): int
    {
        $fn = $this->ct->methodFn($n->class, $n->method);
        if ($fn === '' || !isset($this->callees[$fn])) {
            $this->libraryRefuse($this->fn, 'a call of ' . \ltrim($n->class, '\\') . '::' . $n->method . '()');
        }
        $fd = $this->callees[$fn];
        if (self::takesThis($fd)) {
            // `parent::m()` of a class that is not the library's: that body, whatever the object's class
            return $this->importCall('p', $fn, $n->args, self::boundParams($fd->params), $n->type, $n, $this->scopeClass());
        }
        $vis = $this->ct->classes[$n->class]->methodMeta[$n->method]->visibility ?? '';
        return $this->excSite($n->method, $this->importCall('s', \ltrim($n->class, '\\') . '::' . $n->method, $n->args, self::boundParams($fd->params), $n->type, $n,
            $vis === 'public' ? '' : $this->scopeClass()), $n->type);
    }

    /** `$d` as `$method` returned it: an exception `new static` of {@see LibSource::add} made says this site, not the added method. */
    private function excSite(string $method, int $d, Type $t): int
    {
        if ($this->f->file !== '' && \str_starts_with($method, LibSource::ADDED . 'new_') && $this->ct->isA(\ltrim((string)$t->class, '\\'), 'Throwable')) {
            $this->call(ObjectRuntime::EXC_SITE, [$d, $this->kInt($this->curLine), $this->fileLit()], '');
        }
        return $d;
    }

    /**
     * The parameters whose types the arguments convert to: those up to a variadic one.
     * @param Param[] $ps
     * @return Param[]
     */
    private static function boundParams(array $ps): array
    {
        /** @var Param[] $out */
        $out = [];
        foreach ($ps as $p) {
            $out[] = $p;
            if ($p->variadic) {
                break;
            }
        }
        return $out;
    }

    private function importInstanceOf(Instanceof_ $n): int
    {
        return $this->importCall('i', \ltrim($n->class, '\\'), [$n->operand], [], Type::bool_(), $n);
    }

    /** Branch on the object in cell `$c` being a `$class`. */
    private function importIsA(string $class, int $c, LirBlock $yes, LirBlock $no): void
    {
        if (\ltrim($class, '\\') === '') {
            $this->br($yes);
            return;
        }
        $name = NativeLib::import(['i', \ltrim($class, '\\'), 'bool', 'mixed']);
        $this->emit(new LirOp('cbr', -1, [$this->call(self::symbol($name), [$c], 'i')], 0, true, '', 'ne', $yes->id, $no->id));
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
            if ($base === '__nat_dyn_vis' || $base === '__nat_call_meth') {
                NativeLib::$names['>'] = true;
            }
            // (what the front end makes of these calls holds the program's own names: made of the public one there)
            $rec = ['f', ['__mc_constant' => 'constant', '__mc_defined' => 'defined', '__mc_defined_functions' => 'get_defined_functions',
                '__mc_closure_from' => 'Closure::fromCallable'][$base] ?? \ltrim($base, '\\')];
        }
        $rec[] = NativeLib::hint($fd->returnType);
        foreach ($fd->params as $p) {
            $rec[] = NativeLib::paramHint($p);
        }
        $scope = '';
        if ($rec[1] === 'constant' || $rec[1] === 'Closure::fromCallable') {
            // (what they name is seen from the class scope of the caller)
            $in = $this->fn;
            $this->fn = $from;
            $scope = $this->scopeClass();
            $this->fn = $in;
        }
        return self::symbol(NativeLib::import($rec, $scope));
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
            if (\str_starts_with($s, 'nrt_enum_')) {
                // (an enum's cases are told by address too)
                unset($keep[$s]);
                continue;
            }
            if ($s === self::DYN_SITE) {
                NativeLib::$uses['dynsite'] = true;
                unset($keep[$s]);
                continue;
            }
            if (\str_starts_with($s, 'nrt_') && \preg_match('/^nrt_(g|en|cd_clo|cct_clo|clv|dsite|cs|chk|jtxt)_|^nrt_chr$/', $s) !== 1) {
                throw new \RuntimeException('a native library cannot hold a table over the program\'s classes yet (' . $s . ')');
            }
            foreach ($this->relocs[$s] ?? [] as $to) {
                if (!isset($keep[$to])) {
                    $keep[$to] = true;
                    $work[] = $to;
                }
            }
        }
        foreach ($this->usedEnums as $en => $_) {
            NativeLib::$uses["enum\t" . (string)$en] = true;
        }
        $this->data = \array_intersect_key($this->data, $keep);
        $this->ptrData = \array_intersect_key($this->ptrData, $keep);
        $this->rwData = \array_intersect_key($this->rwData, $keep);
        $this->relocs = \array_intersect_key($this->relocs, $this->rwData + $this->ptrData);
    }

    /**
     * The stdlib's own object: what each of its functions needs ({@see PrebuiltStdlib::demand}).
     * @param LirFunc[] $lirs
     * @param LirFunc[] $helpers the runtime's
     * @return array<string, string[]>
     */
    public function libraryDemand(array $lirs, array $helpers): array
    {
        /** @var array<string, string> $tag */
        $tag = [];
        foreach (NativeLib::$imports as $n => $_) {
            $tag[self::symbol((string)$n)] = 'i' . (string)$n;
        }
        $tag[StdRuntime::STDIO_PTRS] = 'ustdio';
        $tag[self::CC_EXC] = 'uccexc';
        foreach (NativeLib::$needs + self::LIBRARY_NEEDS as $s => $_) {
            $tag[(string)$s] = 'n' . (string)$s;
        }
        foreach (NativeLib::$raises as $cs => $_) {
            [$c, $shape] = \explode('|', (string)$cs, 2);
            foreach ([true, false] as $trace) {
                $tag[$shape === '' ? $this->raiseHelperSym($c, $trace) : $this->raisePartsSym($c, $shape, $trace)] = 'e' . (string)$cs;
            }
            $tag[$this->raiseSym($c)] ??= 'e' . $c . '|';
        }
        foreach (NativeLib::$uses as $u => $_) {
            $f = \explode("\t", (string)$u);
            if ($f[0] === 'static') {
                $tag['nrt_g_' . \substr(self::symbol(\ltrim($f[1], '@')), 4)] = 'u' . (string)$u;
            } elseif ($f[0] === 'dynsite') {
                $tag[self::DYN_SITE] = 'u' . (string)$u;
            } elseif ($u !== 'stdio' && $u !== 'ccexc') {
                throw new \RuntimeException('the stdlib as a native library: ' . (string)$u);
            }
        }
        return PrebuiltStdlib::demand($lirs, $helpers, \array_fill_keys(\array_keys($this->data + $this->ptrData + $this->rwData), true), $this->relocs, $tag);
    }

    /**
     * The slots of the library's classes, as its code was compiled to touch them: written into the `.sig` by the library, held
     * against what the program made of the same declarations.
     * @return array<string, string>
     */
    private function libraryLayouts(): array
    {
        /** @var array<string, string> $out */
        $out = [];
        foreach (NativeLib::$classes as $c => $_) {
            $c = (string)$c;
            $cd = $this->ct->has($c) && self::enumNamed($c) === null ? $this->ct->classes[$c] : null;
            if ($cd === null) {
                continue;
            }
            /** @var string[] $s */
            $s = ['size ' . (string)$cd->initMapOffset . '+' . (string)$cd->boundMapWords];
            foreach ($cd->propertyNames as $p) {
                if (!$this->statedSlot($c, $p)) {
                    $s[] = $p . ':' . (string)$cd->propertyOffset($p);
                    continue;
                }
                $s[] = (isset(Program::$tref[$c . '::' . $p]) ? '&' : '') . $p . ':' . (string)$cd->propertyOffset($p) . ':' . NativeLib::slotRepr($this->isBindable($c, $p) ? $this->rawType($c, $p) : $this->slotType($c, $p))
                    . ($cd->initChecked($p) ? '?' : '');
            }
            $out[$c] = \implode(',', $s);
        }
        return $out;
    }

    public function noteLayouts(): void
    {
        NativeLib::$layouts = $this->libraryLayouts();
    }

    /** The names the library's code spells: a function or method a dynamic call of the program may reach by one ({@see closureCallees}). */
    public function noteNames(): void
    {
        foreach (['f' => self::$fnLits, 's' => self::$strLits] as $k => $set) {
            foreach ($set as $s => $_) {
                if (!\str_contains((string)$s, LibSource::WORLD) && \preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*(::[A-Za-z_][A-Za-z0-9_]*)?$/D', (string)$s) === 1 && ($k === 'f' || !isset(self::$fnLits[$s]))) {
                    NativeLib::$names[$k . "\t" . (string)$s] = true;
                }
            }
        }
        if (self::$allMethods) {
            NativeLib::$names['*'] = true;
        }
    }

    /** Refuses a library whose classes this program lays out otherwise. */
    public function checkLayouts(): void
    {
        foreach ($this->libraryLayouts() as $c => $got) {
            $want = NativeLib::$layouts[$c] ?? '';
            if ($got !== $want) {
                throw new \RuntimeException('class ' . $c . ' of ' . NativeLib::$classes[$c] . ' was compiled with the slots ' . $want . ', this program has ' . $got);
            }
        }
    }

    /**
     * The typed slots a reference can be taken to agree between a library and its programs: in the library every one that is
     * neither private nor readonly beside those its own code takes one to; in a program what the `.sig` says.
     */
    private function trefLibrary(): void
    {
        Program::$bindable = [];
        foreach (NativeLib::$classes as $c => $_) {
            $c = (string)$c;
            $cd = $this->ct->has($c) && self::enumNamed($c) === null ? $this->ct->classes[$c] : null;
            foreach ($cd === null ? [] : $cd->propertyNames as $p) {
                if (!$this->statedSlot($c, $p)) {
                    continue;
                }
                if (NativeLib::$building) {
                    if ($cd->propertyMeta[$p]->visibility !== 'private') {
                        $this->trefMark(new \Compile\Mir\PropertyAccess_(new \Compile\Mir\LoadLocal('this', Type::obj($c)), $p, Type::cell()));
                    }
                    continue;
                }
                $is = \str_contains(',' . (NativeLib::$layouts[$c] ?? '') . ',', ',&' . $p . ':');
                foreach ($this->ct->classes as $x => $xd) {
                    if (\in_array($p, $xd->propertyNames, true) && $this->ct->isA((string)$x, $c)) {
                        if ($is) {
                            Program::$tref[$x . '::' . $p] ??= '';
                        } else {
                            unset(Program::$tref[$x . '::' . $p]);
                        }
                    }
                }
            }
        }
        if (\getenv('NBE_RAW_SLOTS') === '1') {
            $this->markBindable();
        }
    }

    private function markBindable(): void
    {
        foreach (Program::$tref as $key => $_) {
            [$c, $p] = \explode('::', (string)$key, 2);
            if (!$this->ct->has($c) || !$this->librarySlot($c, $p)) {
                continue;
            }
            // cells for good: an untyped slot, a union, an enum, a slot whose own type is a cell (`?int`, `?array`), and a
            // `__` one, which has no init bit ({@see ClassTable::grantInitMaps})
            $t = $this->trefDeclType($c, $p);
            if ($t === null || $t->kind === Type::KIND_CELL || self::kind($this->rawType($c, $p)) === 'c'
                || ($this->ct->classes[$c]->propertyMeta[$p]->typeHint ?? '') === '' || \str_starts_with($p, '__')
                // (an enum array boxes by conversion, not by tagging its pointer)
                || ($t->kind === Type::KIND_ARRAY && self::enumElems($this->rawType($c, $p)))) {
                continue;
            }
            if ($this->ct->classes[$c]->initMapBit($p) < 0) {
                throw new \LogicException('bindable slot ' . $key . ' has no init bit');
            }
            Program::$bindable[$key] = true;
        }
        // a slot a class of the program declares again is the library's: its methods reach it by the bound bit
        foreach (Program::$tref as $key => $_) {
            [$c, $p] = \explode('::', (string)$key, 2);
            if (isset(Program::$bindable[$key]) || !$this->ct->has($c)) {
                continue;
            }
            $cd = $this->ct->classes[$c];
            for ($a = $cd->parent; $a !== '' && $this->ct->has($a) && !isset(Program::$bindable[$a . '::' . $p]); $a = $this->ct->classes[$a]->parent) {
            }
            if ($a === '' || !$this->ct->has($a) || $this->ct->classes[$a]->propertyOffset($p) !== $cd->propertyOffset($p)) {
                continue;
            }
            $want = NativeLib::slotRepr($this->rawType($a, $p));
            $got = NativeLib::slotRepr($this->rawType($c, $p));
            if ($want !== $got || $this->ct->classes[$a]->initMapBit($p) !== $cd->initMapBit($p)) {
                throw new \RuntimeException('class ' . $c . ' declares $' . $p . ' of library class ' . $a . ' again as ' . $got . ', the library has ' . $want);
            }
            Program::$bindable[$key] = true;
        }
    }

    /** A global variable's cell is the program's; what a library may name is one whose type no program chooses, a superglobal. */
    private function importGlobal(string $cell): void
    {
        if (\preg_match('/^@g__(SERVER|GET|POST|COOKIE|FILES|ENV|REQUEST|SESSION)$/', $cell) !== 1) {
            $this->libraryRefuse($this->fn, 'global variable $' . \substr($cell, 3));
        }
        NativeLib::$uses["global\t" . $cell . "\t" . $this->globalRepr($cell)] = true;
    }

    private function globalRepr(string $cell): string
    {
        $t = $this->globalBinding[$cell] ?? null;
        return $t === null ? '' : NativeLib::slotRepr($t);
    }

    /** The static cells the linked libraries name: used, so `__main` gives them their start value. */
    private function linkStatics(): void
    {
        foreach (NativeLib::$uses as $u => $_) {
            $u = (string)$u;
            if (!\str_starts_with($u, "late\t")) {
                continue;
            }
            [$of, $p] = \explode('::', \substr($u, 5), 2);
            foreach ($this->ct->classes as $c => $cd) {
                if ((string)$c !== $of && \in_array($p, $cd->staticPropNames, true) && $this->ct->isA((string)$c, $of)) {
                    // ponytail: the library's code holds one cell; a cell per called class needs an accessor per access
                    throw new \RuntimeException('class ' . (string)$c . ' declares static property $' . $p . ' again, which a method of library class ' . $of
                        . ' reads as static::$' . $p . ': a native library cannot serve both');
                }
            }
        }
        foreach (NativeLib::$linked ? $this->ct->classes : [] as $c => $cd) {
            foreach ($cd->staticPropNames as $i => $p) {
                $g = '@' . \str_replace('\\', '_', (string)$c) . '__sp_' . $p;
                foreach (['i', 'f', 's', 'a', 'o', 'c'] as $k) {
                    if (isset(NativeLib::$uses["static\t" . $g . "\t" . $k])) {
                        $this->globalUsed[$g] ??= $k === 'c' || $cd->staticPropTypes[$i]->kind === Type::KIND_UNKNOWN ? Type::cell() : $cd->staticPropTypes[$i];
                    }
                }
            }
        }
    }

    /**
     * The library's closures: their descriptors, drop and rebind functions, every part a program may ask of one; the argument
     * positions they take by reference ({@see dynRefPos} of the program).
     * @return LirFunc[]
     */
    public function libraryClosures(): array
    {
        $this->cloViews = true;
        $this->cloRebinds = true;
        foreach (self::$thunks as $n => $t) {
            foreach (\str_starts_with((string)$n, '__closure_') ? $t[6] : [] as $i => $_) {
                NativeLib::$refArgs[$i] = \min(NativeLib::$refArgs[$i] ?? \PHP_INT_MAX, (int)$t[0]);
            }
        }
        return $this->closureFunctions();
    }

    /** What the linked libraries name of this program's data ({@see NativeLib::$uses}). */
    private function linkData(): void
    {
        foreach (NativeLib::$uses as $u => $_) {
            if ($u === 'dynsite') {
                $this->dynSiteRec('');
                continue;
            }
            if ($u === 'stdio') {
                $this->stdioData();
                continue;
            }
            if ($u === 'ccexc') {
                $this->rt->bss[self::CC_EXC] = 8;
                continue;
            }
            $f = \explode("\t", (string)$u);
            if ($f[0] === 'enum') {
                $this->usedEnums[$f[1]] = true;
            } elseif ($f[0] === 'tref') {
                [$c, $p] = \explode('::', $f[1], 2);
                $this->trefSym($c, $p);
            } elseif ($f[0] === 'global') {
                if ($this->globalRepr($f[1]) !== $f[2]) {
                    throw new \RuntimeException('a library was compiled with $' . \substr($f[1], 3) . ' as ' . $f[2] . ', this program has ' . $this->globalRepr($f[1]));
                }
                $this->cellSym($f[1]);
            } elseif ($f[0] === 'static') {
                if (!isset($this->globalUsed[$f[1]]) || $this->staticKind($this->globalUsed[$f[1]], $f[1]) !== $f[2]) {
                    throw new \RuntimeException('a library was compiled with static property ' . $f[1] . ' as ' . $f[2] . ', this program has ' . (isset($this->globalUsed[$f[1]]) ? $this->globalUsed[$f[1]]->toString() : 'none'));
                }
                $this->globalSym($f[1], $f[2] === 'c');
            }
        }
    }

    /** What the linked libraries call of this program: raise helpers, per-program functions, the exit marker. */
    public function linkLibraries(Runtime $rt): void
    {
        $this->linkData();
        $this->checkLayouts();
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
