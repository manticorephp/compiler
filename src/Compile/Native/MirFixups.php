<?php

namespace Compile\Native;

use Compile\Mir\ArrayLit;
use Compile\Mir\Box_;
use Compile\Mir\Foreach_;
use Compile\Mir\LoadLocal;
use Compile\Mir\StoreLocal;
use Compile\Mir\IntConst;
use Compile\Mir\Module;
use Compile\Mir\Node;
use Compile\Mir\Return_;
use Compile\Mir\Spread_;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\Type;

/**
 * Native-only normalisations of the front end's MIR, run once before {@see Lower} sees it ({@see Program::build}).
 * Each one rewrites a shape the front end emits into an equivalent one the lowering already takes.
 */
final class MirFixups
{
    /** @var array<string, array<int, bool>> lowercased method name → argument positions some method of that name takes by reference */
    private static array $methodRefArgs = [];

    /** Some code calls `Closure::bind` / `->bindTo` / `->call` (Lower's walk: a rebound `$this` may be any class). */
    public static bool $rebinds = false;

    /** @var array<int, bool> property reads php makes quietly (spl_object_id): a nullsafe chain spilled to the left of `??` */
    public static array $quietReads = [];

    /** @var array<string, bool> global cells (`@g_x`) some function takes a REF cell of ({@see refCellGlobals}) */
    public static array $refCellGlobals = [];

    /** @var array<int, string> a field read of a parameter {@see shapeParams} re-typed (spl_object_id): the shape its error names */
    public static array $shapeWhere = [];

    /** @var Node[] the nodes {@see note} gave a key to */
    public static array $noted = [];

    /**
     * The key of `$n` in a map that outlives its body: its spl_object_id, with the node kept alive until the lowering
     * ends. A body is released once lowered ({@see Lower::releaseMir}), and a node the lowering makes afterwards would
     * take the freed id and answer to the stale entry.
     */
    public static function note(Node $n): int
    {
        self::$noted[] = $n;
        return \spl_object_id($n);
    }

    public static function run(Module $m): void
    {
        $fe = 0;
        /** @var ?ClassTable $ct */
        $ct = null;
        Lower::cellArrayRefs($m);
        self::noValueReturns($m);
        self::erasedFuncArgs($m);
        ClassTable::$throwableStr = false;
        ReflData::$lits = [];
        self::reflectScan($m);
        self::$rebinds = false;
        self::$noted = [];
        self::$quietReads = [];
        self::$shapeWhere = [];
        /** @var array<int, int> $lateThis closure id → index of its untyped `$this` capture */
        $lateThis = [];
        foreach ($m->functions as $fd) {
            if (!\str_starts_with($fd->name, '__closure_') || !\ctype_digit(\substr($fd->name, 10))) {
                continue;
            }
            foreach ($fd->params as $i => $p) {
                if ($p->name === 'this' && $p->type->kind === Type::KIND_UNKNOWN) {
                    // a top-level closure's late-bound `$this` the front end did not type (bound later to a run-time
                    // object): a cell, and the body's untyped values with it, so members dispatch on the run-time class
                    $p->type = Type::cell();
                    $lateThis[(int)\substr($fd->name, 10)] = (int)$i;
                    self::cellifyUnknown($fd->body);
                }
            }
        }
        /** @var array<string, \Compile\Mir\FunctionDef> $fns */
        $fns = [];
        self::$methodRefArgs = [];
        foreach ($m->functions as $fd) {
            $fns[$fd->name] = $fd;
            $cut = \strpos($fd->name, '__', 1);
            if ($cut !== false) {
                // the argument positions any method of this name takes by reference (a leading `$this` skipped)
                $skipThis = $fd->params !== [] && $fd->params[0]->name === 'this' ? 1 : 0;
                foreach ($fd->params as $pi => $p) {
                    if ($p->byRef && $pi >= $skipThis) {
                        self::$methodRefArgs[\strtolower(\substr($fd->name, $cut + 2))][$pi - $skipThis] = true;
                    }
                }
            }
        }
        self::refCellGlobals($m);
        foreach ($m->functions as $fd) {
            if (!$fd->isPrelude) {
                self::shapeParams($fd);
            }
            self::pruneTypeConds($fd->body);
            self::cellForeachValues($fd->body);
            self::unknownElemLocals($fd);
            self::quietNullsafe($fd->body);
            self::nullStatics($fd->body);
            self::undefinedObjReads($fd);
            $cellStores = self::cellStores($fd->body);
            $arrayLocals = self::arrayLocals($fd->body);
            $nullSeen = Lower::nullObserved($fd->body);
            /** @var array<string, Type> $ptrLocals */
            $ptrLocals = [];
            $nullLocals = self::nullLocals($fd, $ptrLocals);
            $nullArrays = self::nullArrayLocals($fns, $fd, $arrayLocals);
            $mixedElem = self::mixedElemLocals($fd->body);
            if ($fd->returnType->kind === Type::KIND_NULL && \str_starts_with($fd->name, '__closure_')) {
                // a closure the front end typed `null` (its only return is `return null;`): called through the closure
                // ABI, which answers a cell ({@see Lower::eraseCallables} types untyped closures so)
                $fd->returnType = Type::cell();
            }
            $ptrRet = $fd->returnType->class === 'Ffi\\Ptr';
            $user = self::userCode($m, $fd);
            /** @var Node[] $stack */
            $stack = [$fd->body];
            while ($stack !== []) {
                $n = \array_pop($stack);
                if ($n instanceof \Compile\Mir\Closure_ && isset($lateThis[$n->id]) && isset($n->captures[$lateThis[$n->id]])
                    && $n->captures[$lateThis[$n->id]]->type->kind === Type::KIND_UNKNOWN) {
                    $n->captures[$lateThis[$n->id]] = new \Compile\Mir\NullConst(Type::cell());
                }
                if (($n instanceof \Compile\Mir\MethodCall_ && (\strcasecmp($n->method, 'bindTo') === 0 || \strcasecmp($n->method, 'call') === 0)
                        // (not another class's `call` / `bindTo`: a known non-Closure receiver, a scalar / array first argument)
                        && !($n->object->type->kind === Type::KIND_OBJ && !Type::isClosureLike($n->object->type) && \strcasecmp((string)$n->object->type->class, 'Closure') !== 0)
                        && !(isset($n->args[0]) && \in_array($n->args[0]->type->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_STRING, Type::KIND_BOOL, Type::KIND_ARRAY], true)))
                    || ($n instanceof \Compile\Mir\StaticCall_ && \strcasecmp($n->method, 'bind') === 0 && \strcasecmp(\ltrim($n->class, '\\'), 'Closure') === 0)) {
                    self::$rebinds = true;
                }
                if ($n instanceof \Compile\Mir\StringConst && $user) {
                    ReflData::$lits[\strtolower(\ltrim($n->value, '\\'))] = true;
                }
                if (($n instanceof \Compile\Mir\PropertyAccess_ || $n instanceof \Compile\Mir\StoreProperty) && $n->object instanceof \Compile\Mir\LoadLocal
                    && $n->object->type->kind === Type::KIND_UNION && ($sc = self::sharedSlotClass($ct ??= new ClassTable($m), $n->object->type, $n->property)) !== null) {
                    // `$p->j` on a `K|H` local where every class holds the slot its common declarer laid out: read and
                    // addressed as that class's (a by-ref argument, an element write), not switched per class
                    $n->object->type = Type::obj($sc);
                }
                if ($n instanceof \Compile\Mir\MethodCall_ && $n->type->kind === Type::KIND_UNKNOWN && $n->object->type->kind === Type::KIND_CELL) {
                    // a method call on a cell receiver: per class at run time, its result boxed (LowerCellObjects::cellMethodCall)
                    $n->type = Type::cell();
                }
                if ($n instanceof \Compile\Mir\MethodCall_ && $n->direct === '' && $n->method === '__construct' && $n->object->type->kind === Type::KIND_OBJ
                    && \str_ends_with($fd->name, '__' . \Compile\Mir\Passes\TrampolineSynth::CTOR_CALL)) {
                    // `ReflectionMethod::invoke` of `C::__construct` (its trampoline) runs C's body on the object: the method
                    // the reflector names, no dispatch over the subclasses' constructors
                    $ctorFn = ($ct ??= new ClassTable($m))->methodFn(\ltrim((string)$n->object->type->class, '\\'), '__construct');
                    if ($ctorFn !== '') {
                        $n->direct = $ctorFn;
                    }
                }
                if ($n instanceof \Compile\Mir\MethodCall_ && $n->type->kind === Type::KIND_UNKNOWN && $n->direct === ''
                    && self::noImpl($ct ??= new ClassTable($m), $n)) {
                    // a method no class the receiver can be has (nor `__call`): php's Error at the call (LowerObjects::methodCall),
                    // the value never read; a cell so the consumer lowers
                    $n->type = Type::cell();
                }
                if (!ClassTable::$throwableStr && $user && self::throwableStr($ct ??= new ClassTable($m), $n)) {
                    ClassTable::$throwableStr = true;
                }
                if ($n instanceof \Compile\Mir\Call && ($n->function === 'array_shift' || $n->function === 'array_pop') && \count($n->args) === 1
                    && ($n->args[0]->type->kind === Type::KIND_CELL || $n->args[0]->type->kind === Type::KIND_NULL) && isset($fns['__nat_' . $n->function . '_ref'])
                    && ($n->args[0] instanceof LoadLocal || $n->args[0] instanceof \Compile\Mir\PropertyAccess_ || $n->args[0] instanceof \Compile\Mir\ArrayAccess_
                        || $n->args[0] instanceof \Compile\Mir\StaticProp_)) {
                    // of a cell lvalue (a local, property, element, static): the array by reference (prelude/native/arrays.php), its TypeError for a non-array
                    $n->function = '__nat_' . $n->function . '_ref';
                    $n->type = Type::cell();
                }
                if ($n instanceof \Compile\Mir\ArrayAccess_ && $n->type->kind === Type::KIND_UNKNOWN && $n->array->type->kind === Type::KIND_OBJ) {
                    // `$x[$k]` over an object typed by an interface that does not declare ArrayAccess (an implementer
                    // does): offsetGet's `mixed`, a cell
                    $n->type = Type::cell();
                }
                if ($n instanceof \Compile\Mir\Call && $n->function === '__mc_require_value' && isset($fns['__mc_incl_resolve'])) {
                    // `require` / `include`'s value: the program's resolver over its compile units (Main's `__mc_native_incl_resolve`)
                    $n->function = '__mc_incl_resolve';
                }
                if ($n instanceof \Compile\Mir\Call && $n->function === 'array_unshift' && \count($n->args) >= 2
                    && ($n->args[0]->type->kind === Type::KIND_CELL || $n->args[0]->type->kind === Type::KIND_NULL) && isset($fns['__nat_array_unshift_ref'])
                    && ($n->args[0] instanceof LoadLocal || $n->args[0] instanceof \Compile\Mir\PropertyAccess_ || $n->args[0] instanceof \Compile\Mir\ArrayAccess_
                        || $n->args[0] instanceof \Compile\Mir\StaticProp_)) {
                    // the same for array_unshift (its values a variadic pack: one array literal, as the front end passes it)
                    $n->function = '__nat_array_unshift_ref';
                    $spread = false;
                    foreach ($n->args as $a) {
                        $spread = $spread || $a instanceof Spread_;
                    }
                    if (!$spread) {
                        $els = [];
                        foreach (\array_slice($n->args, 1) as $a) {
                            $els[] = new \Compile\Mir\ArrayElement_(null, $a);
                        }
                        $n->args = [$n->args[0], new ArrayLit($els, Type::vec(Type::cell()))];
                    }
                }
                if (($n instanceof \Compile\Mir\ArrayAccess_ && $n->array->type->isArray()) || ($n instanceof \Compile\Mir\StoreElement && $n->array->type->isArray())) {
                    // a float key of an array is truncated (php's key cast; a null index here is the append `[]`)
                    $n->index = self::castKey($n->index, false);
                } elseif (($n instanceof \Compile\Mir\ArrayAccess_ || $n instanceof \Compile\Mir\StoreElement) && $n->array->type->kind === Type::KIND_CELL
                    && $n->index->type->kind === Type::KIND_FLOAT) {
                    // a float key of a cell base: an ArrayAccess object takes the float, an array its key cast (a cell key does both;
                    // a null index stays: it is the append `[]` of a write or a reference, LowerCellObjects::arrArmKey boxes a read's)
                    $n->index = new \Compile\Mir\Box_($n->index, Type::cell());
                }
                if ($n instanceof \Compile\Mir\Call && !isset($fns[$n->function]) && \strtolower($n->function) !== $n->function
                    && (isset($fns[\strtolower($n->function)]) || isset(Lower::BUILTIN_SET[\strtolower($n->function)])
                        || \in_array(\strtolower($n->function), \Compile\Mir\UndefinedFunctionScan::BUILTIN_NAMES, true))) {
                    // function names are case-insensitive (a folded `$f = 'STRTOUPPER'; $f(…)`)
                    $n->function = \strtolower($n->function);
                }
                if ($n instanceof \Compile\Mir\Call && $n->function === 'array_key_exists' && \count($n->args) === 2 && $n->args[1]->type->isArray()) {
                    $n->args[0] = self::castKey($n->args[0], true);
                }
                if ($n instanceof \Compile\Mir\ArrayLit) {
                    foreach ($n->elements as $el) {
                        if ($el->key !== null) {
                            $el->key = self::castKey($el->key, true);
                        }
                    }
                }
                if ($n instanceof \Compile\Mir\Call && $n->function === 'get_exception_handler' && $n->args === []) {
                    // natively set_exception_handler keeps its stack in __nat_xh_stack (LowerExceptions::exceptionHandler)
                    $n->function = '__nat_xh_stack';
                    $n->args = [new IntConst(0, Type::int_()), new \Compile\Mir\NullConst(Type::null_())];
                }
                if ($n instanceof \Compile\Mir\Call && ($n->function === 'count' || $n->function === 'sizeof') && \count($n->args) === 2
                    && $n->args[1] instanceof \Compile\Mir\IntConst && $n->args[1]->value === 0) {
                    // `count($x, COUNT_NORMAL)`: the one-argument count (LowerExprs routes every other mode)
                    $n->args = [$n->args[0]];
                }
                if ($n instanceof \Compile\Mir\NewDynObj && $n->type->kind === Type::KIND_UNKNOWN) {
                    // an untyped `new $c`: the object as a cell ({@see LowerRefl::newDyn})
                    $n->type = Type::cell();
                }
                if ($n instanceof \Compile\Mir\NewDynObj && !$user && $n->classExpr instanceof LoadLocal) {
                    // internal code naming its class in a local (`$cls = 'Filter\\FilterFailedException'; new $cls(…)`: the
                    // stdlib cannot spell a prelude class): that class is rooted in the registry ({@see ReflData::roots})
                    foreach (self::stringStores($fd->body, $n->classExpr->name) ?: (self::capturedStrings($m, $fd, $n->classExpr->name) ?: self::paramStrings($m, $fd, $n->classExpr->name)) as $lit) {
                        self::rootClass($m, $lit);
                        if (PrebuiltStdlib::$building) {
                            PrebuiltStdlib::$builds[$lit] = true;
                        }
                    }
                }
                if ($n instanceof \Compile\Mir\Invoke_ && $n->callee instanceof \Compile\Mir\DynProp_) {
                    // `$o->$m(args)`: the callable array `[$o, $m]` (the dynamic-call tables find the method)
                    $dp = $n->callee;
                    // through `__nat_dyn_vis`: php's visibility Errors / `__call` for a method out of the site's scope
                    $n->callee = new \Compile\Mir\Call('__nat_dyn_vis', [
                        new \Compile\Mir\Call('__mir_to_cell', [$dp->object], Type::cell()),
                        new \Compile\Mir\Call('__mir_to_cell', [$dp->name], Type::cell()),
                        new \Compile\Mir\StringConst(\ltrim($dp->scope, '\\'), Type::string_()),
                    ], Type::cell());
                }
                if ($ptrRet && $n instanceof Return_ && $n->value !== null) {
                    // `return null` (or a null arm of `return $c ? $p : null`) from a `?Ffi\Ptr` function: an address
                    // natively, null is 0
                    if ($n->value->kind === Node::KIND_NULL_CONST) {
                        $n->value = new IntConst(0, $fd->returnType);
                    } elseif ($n->value instanceof \Compile\Mir\Ternary) {
                        $t = $n->value;
                        if ($t->then !== null && $t->then->kind === Node::KIND_NULL_CONST) {
                            $t->then = new IntConst(0, $fd->returnType);
                        }
                        if ($t->else_->kind === Node::KIND_NULL_CONST) {
                            $t->else_ = new IntConst(0, $fd->returnType);
                        }
                        $t->type = $fd->returnType;
                    }
                }
                if ($n instanceof StoreStaticProp_ && $n->declared !== null && self::closureLike($n->declared)) {
                    // the class's slot type is erased to a cell ({@see Lower::eraseCallables}); the store's copy of it too
                    $n->declared = Type::cell();
                }
                if ($n instanceof \Compile\Mir\Ternary && $n->then !== null && $n->type->kind === Type::KIND_BOOL && self::undeclaredIsA($m, $n->cond)) {
                    // `is_a($e, 'PDOException') && $e->sqlstate …` with no such class in the program: the test is false
                    // and the arm, typed against a class that is not there, never runs
                    $n->then = new \Compile\Mir\BoolConst(false, Type::bool_());
                }
                if ($n instanceof \Compile\Mir\Ternary && $n->then !== null && self::knownTest($n->cond) !== null) {
                    // the same for a conditional (`$cls::X` is `is_object($cls) ? get_class($cls) : $cls`): both arms the live one
                    if (self::knownTest($n->cond)) {
                        $n->else_ = \Compile\Mir\NodeClone::node($n->then);
                    } else {
                        $n->then = \Compile\Mir\NodeClone::node($n->else_);
                    }
                }
                if ($n instanceof \Compile\Mir\If_) {
                    // a type test the front end's own narrowing already answers (a Monomorphize clone keeps the
                    // impossible arm, typed against the clone: `return $d` of an int from a string function): drop it
                    $known = self::knownTest($n->cond);
                    if ($known === false) {
                        $n->then = new \Compile\Mir\Block([], Type::void());
                    } elseif ($known === true) {
                        $n->else = null;
                    }
                }
                if ($n instanceof Foreach_ && $n->array instanceof LoadLocal && \in_array($n->array->type->kind, [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_BOOL, Type::KIND_NULL, Type::KIND_STRING], true)) {
                    // a loop over a local the front end narrowed to a scalar (a Monomorphize clone's dead `is_array`
                    // branch): null or another scalar raises php's warning text as the TypeError
                    // (LowerBuiltins::foreachCell, Lower::stmt for null); the body never runs
                    $n->body = new \Compile\Mir\Block([], Type::void());
                }
                if ($n instanceof Foreach_ && !$n->byRef && $n->iterClass === '' && isset($cellStores[$n->valueVar])
                    && $n->array->type->isArray() && ($n->array->type->element?->kind ?? Type::KIND_CELL) !== Type::KIND_CELL
                    // (an unknown element binds a cell already: cellForeachValues)
                    && $n->array->type->element?->kind !== Type::KIND_UNKNOWN) {
                    // a typed loop value the body also stores as a cell (the front end re-boxes it at a join): the
                    // loop binds a fresh local of the element type and the body's first statement stores it into
                    // the cell local, which takes over the binding's ownership (its drop of the old value, the co-own)
                    $var = $n->valueVar;
                    $tmp = '__nfe' . (string)$fe++;
                    $st = new StoreLocal($var, new LoadLocal($tmp, $n->array->type->element), $n->array->type->element);
                    $st->line = $n->body->line;
                    $st->ownOld = $n->ownDropValue;
                    if (!$n->ownCoOwn) {
                        // the plan co-owned the value by the body's re-box (`$v = $v` then own_retain $v): the store
                        // below co-owns it now, so that retain would count it twice (the element leaked)
                        $n->body->stmts = \array_values(\array_filter($n->body->stmts, fn(Node $s): bool => !($s instanceof \Compile\Mir\MemoryOp_
                            && $s->op === 'own_retain' && $s->target instanceof LoadLocal && $s->target->name === $var)));
                    }
                    $n->ownDropValue = null;
                    $n->ownCoOwn = false;
                    $n->ownBind = null;
                    $n->valueVar = $tmp;
                    \array_unshift($n->body->stmts, $st);
                }
                // a local that only ever holds null (`$n = null; $n instanceof $k`): a cell, the null cell
                if ($n instanceof StoreLocal && isset($nullLocals[$n->name]) && $n->type->kind === Type::KIND_NULL) {
                    $n->type = Type::cell();
                }
                if ($n instanceof StoreLocal && isset($ptrLocals[$n->name]) && $n->type->kind === Type::KIND_NULL && $n->value->kind === Node::KIND_NULL_CONST) {
                    // `$v = null` into a local the other stores type as a string / object (`?string`): its null word
                    $n->type = $ptrLocals[$n->name];
                }
                if ($n instanceof Foreach_ && !$n->byRef && $n->iterClass === '' && $n->array instanceof LoadLocal && isset($mixedElem[$n->array->name])
                    && $n->array->type->isArray() && !$n->array->type->isShape() && $n->array->type->element !== null
                    && $n->array->type->element->kind !== Type::KIND_CELL && $n->array->type->element->kind !== Type::KIND_UNKNOWN) {
                    // a loop over a local the front end typed from another of its stores (a loop head typed from the
                    // pre-loop `$frontier = $mine`, while the body stores `$frontier = $next`, a cell list): the buffer may
                    // hold either, so the loop walks cells, each element decoded by the buffer's hint. ponytail: only a
                    // foreach subject; another read of such a local still trusts the front end's element class
                    $n->array->type = $n->array->type->withElement(Type::cell());
                }
                if ($n instanceof LoadLocal && isset($nullLocals[$n->name]) && $n->type->kind === Type::KIND_NULL) {
                    $n->type = Type::cell();
                }
                if (($n instanceof StoreLocal || $n instanceof LoadLocal) && isset($nullArrays[$n->name])) {
                    // a local holding an array at some stores and null at others: native `[]` is the null buffer, so
                    // the local is a cell local (its array stores boxed, every read the cell) and null stays null
                    $n->type = Type::cell();
                }
                if ($n instanceof StoreLocal && $n->value->kind === Node::KIND_NULL_CONST && ($n->type->kind === Type::KIND_NULL || $n->type->kind === Type::KIND_UNKNOWN)
                    && isset($arrayLocals[$n->name])) {
                    // `$r = null` (typed null / unknown) into a local the other stores type as an array: that array type
                    $n->type = $arrayLocals[$n->name];
                }
                if ($n instanceof StoreLocal && $n->type->isArray() && $n->value->kind === Node::KIND_NULL_CONST && !isset($nullSeen[$n->name])) {
                    // null into a local the front end typed as an array (`$w = null` for stream_select's by-ref sets):
                    // native `[]` is the null buffer, so the empty literal is the same word (cells.md lead decision 2);
                    // a local whose null is observed is a cell (Lower::nullObserved) and keeps the null
                    $n->value = new ArrayLit([], $n->type);
                }
                if ($n instanceof \Compile\Mir\Invoke_ && $n->type->kind === Type::KIND_NULL) {
                    // calling such a closure: its cell (a statement drops it)
                    $n->type = Type::cell();
                }
                if ($n instanceof ArrayLit) {
                    foreach ($n->elements as $el) {
                        // `f(...$args)` forwarded to a variadic packs `[box(spread $args)]`: the box is the list's
                        // element repr, which the spread's own lowering already produces
                        if ($el->value instanceof Box_ && $el->value->value instanceof Spread_) {
                            $el->value = $el->value->value;
                        }
                    }
                }
                foreach ($n->children() as $c) {
                    if ($c !== null) {
                        $stack[] = $c;
                    }
                }
            }
        }
    }

    /** Is `$fd` the program's own code (not the prelude, a prelude class's method or the stdlib)? */
    /**
     * The class that declares `$prop` for every concrete class of union `$t` (inherited, one offset, no magic / hook),
     * else null.
     */
    private static function sharedSlotClass(ClassTable $ct, Type $t, string $prop): ?string
    {
        $ks = $ct->concreteOf($t);
        if ($ks === null || $ks === []) {
            return null;
        }
        $decl = '';
        $off = -1;
        foreach ($ks as $k) {
            $cd = $ct->classes[$k];
            $pm = $cd->propertyMeta[$prop] ?? null;
            $o = $cd->propertyOffset($prop);
            if ($pm === null || $pm->isStatic || $pm->declaringClass === '' || $o < 0 || $cd->propertyWidth($prop) !== 8 || $cd->isStruct || $cd->isExternClass
                || ($cd->propHooks[$prop] ?? null) !== null || $ct->resolve($k, '__get') !== '' || ($off >= 0 && ($o !== $off || $pm->declaringClass !== $decl))) {
                return null;
            }
            $decl = $pm->declaringClass;
            $off = $o;
        }
        return $ct->has($decl) ? $decl : null;
    }

    /**
     * The string literals of user code ({@see ReflData::$lits}): the stdlib demand walk ({@see Lower::externCallees})
     * reads the registry roots before {@see run} fills them, and must root the classes user code spells.
     */
    public static function userLits(Module $m): void
    {
        ReflData::$lits = [];
        foreach ($m->functions as $fd) {
            if (!self::userCode($m, $fd)) {
                continue;
            }
            /** @var Node[] $stack */
            $stack = [$fd->body];
            while ($stack !== []) {
                $n = \array_pop($stack);
                if ($n instanceof \Compile\Mir\StringConst) {
                    ReflData::$lits[\strtolower(\ltrim($n->value, '\\'))] = true;
                }
                foreach ($n->children() as $c) {
                    if ($c !== null) {
                        $stack[] = $c;
                    }
                }
            }
        }
    }

    /** The class `$name` names, if the program has it, into the registry `new $c` reads. */
    private static function rootClass(Module $m, string $name): void
    {
        foreach ($m->classes as $cn => $_) {
            if (\strcasecmp((string)$cn, \ltrim($name, '\\')) === 0) {
                $m->reflectNames[(string)$cn] = true;
                ReflData::$lits[\strtolower((string)$cn)] = true;
            }
        }
    }

    /**
     * The user code that puts every class into the reflection registry (`$m->reflectAll`, and the lits the info classes
     * need): a run-time class name, `new $c`, SplFileInfo's prelude methods. {@see run} applies it before the fixups; the
     * stdlib rounds apply it before their extern walk ({@see Lower::externCallees}), so the walk reaches the methods the
     * registry roots (their stdlib callees are then demanded in round 0, not met as bodiless externs by the final walk).
     */
    public static function reflectScan(Module $m): void
    {
        if (PrebuiltStdlib::$lib !== null) {
            foreach (PrebuiltStdlib::$builds as $c => $_) {
                self::rootClass($m, (string)$c);
            }
        }
        foreach ($m->functions as $fd) {
            if (!self::userCode($m, $fd)) {
                continue;
            }
            /** @var Node[] $stack */
            $stack = [$fd->body];
            while ($stack !== []) {
                $n = \array_pop($stack);
                if ($n instanceof \Compile\Mir\Call && ($n->function === 'is_a' || $n->function === 'is_subclass_of')
                    && \count($n->args) >= 2 && (!($n->args[1] instanceof \Compile\Mir\StringConst)
                        || ((\count($n->args) === 3 || $n->function === 'is_subclass_of') && $n->args[0]->type->kind !== Type::KIND_OBJ))) {
                    // a runtime class name (the target, or a class-string subject): the registry answers it (LowerBuiltins),
                    // every class is in it
                    $m->reflectAll = true;
                }
                if (($n instanceof \Compile\Mir\MethodCall_ && \in_array(\strtolower($n->method), ['getpathinfo', 'getfileinfo', 'openfile'], true))
                    || ($n instanceof \Compile\Mir\NewObj && \in_array(\strtolower($n->class), ['filesystemiterator', 'globiterator', 'recursivedirectoryiterator'], true))) {
                    // (a FilesystemIterator's current() is its getFileInfo())
                    // SplFileInfo's prelude methods `new $c` over the info / file class: the registry builds it
                    $m->reflectAll = true;
                    // the default info / file classes are named by the prelude, not by a user string
                    ReflData::$lits['splfileinfo'] = true;
                    ReflData::$lits['splfileobject'] = true;
                }
                if ($n instanceof \Compile\Mir\NewDynObj) {
                    // `new $c` builds through the reflection registry ({@see LowerRefl::newDyn}): every class is in it
                    $m->reflectAll = true;
                }
                foreach ($n->children() as $c) {
                    if ($c !== null) {
                        $stack[] = $c;
                    }
                }
            }
        }
    }

    /**
     * A reified erased thunk (`C__m$erased`, LowerReify) of a method that reads func_get_args(): its callers push the
     * written count, and the thunk leaves it for the method it calls ({@see LowerObjects::faPush}), so func_num_args()
     * answers what the caller wrote, not the thunk's padded list.
     */
    private static function erasedFuncArgs(Module $m): void
    {
        /** @var array<string, \Compile\Mir\FunctionDef> $by */
        $by = [];
        foreach ($m->functions as $fd) {
            $by[$fd->name] = $fd;
        }
        foreach ($by as $name => $fd) {
            $base = \str_ends_with((string)$name, '$erased') ? ($by[\substr((string)$name, 0, -7)] ?? null) : null;
            if ($base !== null && $base->usesFuncArgs) {
                $fd->usesFuncArgs = true;
            }
        }
    }

    private static function userCode(Module $m, \Compile\Mir\FunctionDef $fd): bool
    {
        if (\str_starts_with($fd->name, NativeLib::PREFIX)) {
            // what a library asks for
            return true;
        }
        // compiler-synthesized functions (`__mc_static_callable…`, the reflection allocators) spell every class as a string
        if ($fd->isPrelude || \str_starts_with($fd->name, '__mc_') || \str_starts_with($fd->name, '__mir_') || \str_starts_with($fd->name, '__nat_')
            || isset(StdlibSource::$internal['f:' . \strtolower($fd->name)])) {
            return false;
        }
        $p = \strpos($fd->name, '__', 1);
        while ($p !== false) {
            $c = $m->classes[\substr($fd->name, 0, $p)] ?? null;
            if ($c !== null) {
                return !$c->isPreludeClass && !$c->isInternal;
            }
            $p = \strpos($fd->name, '__', $p + 1);
        }
        return true;
    }

    /**
     * An untyped function whose every `return <value>` returns a call of a function that never returns a value (a
     * throw-only `B::t()`, a void helper): php's null either way, which no caller reads natively. Its returns become
     * the call as a statement and a bare `return`, so the function is one that returns no value too (to a fixpoint).
     */
    private static function noValueReturns(Module $m): void
    {
        $ct = new ClassTable($m);
        /** @var array<string, bool> $noVal */
        $noVal = [];
        /** @var array<string, \Compile\Mir\FunctionDef> $cand */
        $cand = [];
        foreach ($m->functions as $fd) {
            if ($fd->returnType->kind !== Type::KIND_UNKNOWN || $fd->isGenerator || $fd->returnsByRef || $fd->name === '__main' || $fd->isExtern || $fd->ffiSymbol !== null
                || \str_starts_with($fd->name, '__closure_')) {
                continue;
            }
            $vals = self::valueReturns($fd->body);
            if ($vals === []) {
                $noVal[$fd->name] = true;
            } else {
                $cand[$fd->name] = $fd;
            }
        }
        do {
            $changed = false;
            foreach ($cand as $name => $fd) {
                $ok = true;
                foreach (self::valueReturns($fd->body) as $r) {
                    $ok = $ok && $r->value !== null && self::noValueCall($ct, $noVal, $r->value);
                }
                if ($ok) {
                    self::splitReturns($fd->body);
                    $noVal[$name] = true;
                    unset($cand[$name]);
                    $changed = true;
                }
            }
        } while ($changed);
    }

    /** @return Return_[] the `return <value>` statements under `$n` (closures are their own functions) */
    private static function valueReturns(Node $n): array
    {
        if ($n instanceof Return_) {
            return $n->value !== null ? [$n] : [];
        }
        if ($n instanceof \Compile\Mir\Closure_) {
            return [];
        }
        /** @var Return_[] $out */
        $out = [];
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($c !== null) {
                foreach (self::valueReturns($c) as $r) {
                    $out[] = $r;
                }
            }
        }
        return $out;
    }

    /** `return f()` → `f(); return;` in every statement list under `$n`. */
    private static function splitReturns(Node $n): void
    {
        if ($n instanceof \Compile\Mir\Closure_) {
            return;
        }
        if ($n instanceof \Compile\Mir\Block) {
            /** @var Node[] $out */
            $out = [];
            foreach ($n->stmts as $s) {
                if ($s instanceof Return_ && $s->value !== null) {
                    $out[] = $s->value;
                    $s->value = null;
                }
                $out[] = $s;
            }
            $n->stmts = $out;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($c !== null) {
                self::splitReturns($c);
            }
        }
    }

    /** `$x` is an untyped call whose every target is a function of `$noVal`. @param array<string, bool> $noVal */
    private static function noValueCall(ClassTable $ct, array $noVal, Node $x): bool
    {
        if ($x->type->kind !== Type::KIND_UNKNOWN) {
            return false;
        }
        if ($x instanceof \Compile\Mir\Call) {
            return isset($noVal[$x->function]);
        }
        if ($x instanceof \Compile\Mir\StaticCall_) {
            $fn = $ct->methodFn(\ltrim($x->class, '\\'), $x->method, \ltrim($x->staticClass, '\\'));
            return $fn !== '' && isset($noVal[$fn]);
        }
        if ($x instanceof \Compile\Mir\MethodCall_) {
            if ($x->direct !== '') {
                return isset($noVal[$x->direct]);
            }
            $cands = $x->object->type->kind === Type::KIND_OBJ ? $ct->concreteOf($x->object->type) : null;
            if ($cands === null || $cands === []) {
                return false;
            }
            foreach ($cands as $k) {
                $fn = $ct->methodFn($k, $x->method);
                if ($fn === '' || !isset($noVal[$fn])) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /** `$n` converts a Throwable-typed operand to a string (a cast, a concatenation, an echo, `strval`). */
    private static function throwableStr(ClassTable $ct, Node $n): bool
    {
        /** @var Node[] $ops */
        $ops = [];
        if ($n instanceof \Compile\Mir\Cast && $n->target === 'string') {
            $ops = [$n->operand];
        } elseif ($n instanceof \Compile\Mir\Concat) {
            $ops = [$n->left, $n->right];
        } elseif ($n instanceof \Compile\Mir\Echo_) {
            $ops = $n->exprs;
        } elseif ($n instanceof \Compile\Mir\Call && \in_array($n->function, ['strval', 'print', 'printf', 'sprintf', 'preg_replace', 'str_replace'], true)) {
            $ops = $n->args;
        }
        foreach ($ops as $o) {
            if ($o->type->kind === Type::KIND_OBJ && $o->type->class !== null && (\strcasecmp(\ltrim($o->type->class, '\\'), 'Throwable') === 0 || $ct->isA(\ltrim($o->type->class, '\\'), 'Throwable'))) {
                return true;
            }
        }
        return false;
    }

    /**
     * No class receiver `$n->object` can be (closed world) has method `$n->method` or `__call`; none at all (an
     * interface nothing implements: the call is dead, LowerObjects::methodCall traps) counts too.
     */
    private static function noImpl(ClassTable $ct, \Compile\Mir\MethodCall_ $n): bool
    {
        $cands = $n->object->type->kind === Type::KIND_OBJ ? $ct->concreteOf($n->object->type) : null;
        if ($cands === null) {
            return false;
        }
        foreach ($cands as $k) {
            if ($ct->methodFn($k, $n->method) !== '' || $ct->methodFn($k, '__call') !== '') {
                return false;
            }
        }
        return true;
    }

    /**
     * `if (!is_array($x)) { …; continue; }` where `$x` is a typed object (a monomorphized clone of a body that takes
     * arrays and objects, `array_column` over enum cases): the condition is known from the type, so the arm the clone can
     * never take is dropped, and with an arm that always leaves (continue / break / return / throw) the statements
     * after it (no label among them). The dead arm would refuse (an array read of an object) or raise for nothing.
     */
    private static function pruneTypeConds(Node $n): void
    {
        foreach ($n->children() as $c) {
            if ($c !== null) {
                self::pruneTypeConds($c);
            }
        }
        if (!($n instanceof \Compile\Mir\Block)) {
            return;
        }
        $out = [];
        foreach ($n->stmts as $i => $s) {
            $t = $s instanceof \Compile\Mir\If_ ? self::typeTruth($s->cond) : null;
            if ($t === null) {
                $out[] = $s;
                continue;
            }
            $arm = $t ? $s->then : $s->else;
            if ($arm !== null) {
                $out[] = $arm;
            }
            $last = $arm !== null && $arm->stmts !== [] ? $arm->stmts[\count($arm->stmts) - 1] : null;
            if ($last instanceof \Compile\Mir\Continue_ || $last instanceof \Compile\Mir\Break_ || $last instanceof \Compile\Mir\Return_ || $last instanceof \Compile\Mir\Throw_) {
                $rest = \array_slice($n->stmts, $i + 1);
                $labels = false;
                foreach ($rest as $r) {
                    $labels = $labels || self::hasLabel($r);
                }
                if (!$labels) {
                    break;
                }
            }
        }
        $n->stmts = $out;
    }

    /** True / false when `$c` is decided by a local's object type (`is_array` of it, negated); else null. */
    private static function typeTruth(Node $c): ?bool
    {
        if ($c instanceof \Compile\Mir\Not_) {
            $t = self::typeTruth($c->operand);
            return $t === null ? null : !$t;
        }
        if (!($c instanceof \Compile\Mir\Call) || \count($c->args) !== 1 || !($c->args[0] instanceof LoadLocal)) {
            return null;
        }
        $k = $c->args[0]->type->kind;
        // (an object local may still be null: only is_array is decided for it)
        if ($c->function === 'is_array' && (($k === Type::KIND_OBJ && (string)$c->args[0]->type->class !== '')
            || $k === Type::KIND_STRING || $k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL)) {
            return false;
        }
        return null;
    }

    private static function hasLabel(Node $n): bool
    {
        if ($n instanceof \Compile\Mir\Label_) {
            return true;
        }
        foreach ($n->children() as $c) {
            if ($c !== null && self::hasLabel($c)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A global some function takes a REF cell of (`["g" => &$g]` after `global $g`): its static box must hold a cell, a
     * REF cell's box always does (reference-cells.md: a reference agrees with its target's representation), so every
     * function binding that global declares it a cell (Lower::scan boxes its typed stores, unboxes its typed reads).
     */
    private static function refCellGlobals(Module $m): void
    {
        /** @var array<string, bool> $cells */
        $cells = [];
        /** @var \Compile\Mir\StaticLocalDecl_[] $decls */
        $decls = [];
        foreach ($m->functions as $fd) {
            /** @var array<string, string> $gl local name → its global cell */
            $gl = [];
            /** @var string[] $srcs */
            $srcs = [];
            /** @var array<string, int> $seen array local → 1 unset, 2 isset (whole) */
            $seen = [];
            /** @var Node[] $stack */
            $stack = [$fd->body];
            while ($stack !== []) {
                $n = \array_pop($stack);
                if ($n instanceof \Compile\Mir\StaticLocalDecl_ && \str_starts_with($n->cell, '@g_')) {
                    $gl[$n->name] = $n->cell;
                    $decls[] = $n;
                } elseif ($n instanceof \Compile\Mir\RefCell_ && $n->refSource instanceof LoadLocal) {
                    $srcs[] = $n->refSource->name;
                } elseif ($n instanceof \Compile\Mir\Unset_ || $n instanceof \Compile\Mir\Isset_) {
                    foreach ($n->targets as $t) {
                        if ($t instanceof LoadLocal && ($n instanceof \Compile\Mir\Unset_ || $t->type->isArray())) {
                            $seen[$t->name] = ($seen[$t->name] ?? 0) | ($n instanceof \Compile\Mir\Unset_ ? 1 : 2);
                        }
                    }
                }
                foreach ($n->children() as $c) {
                    if ($c !== null) {
                        $stack[] = $c;
                    }
                }
            }
            foreach ($srcs as $s) {
                if (isset($gl[$s])) {
                    $cells[$gl[$s]] = true;
                }
            }
            foreach ($seen as $s => $bits) {
                if ($bits === 3 && isset($gl[$s])) {
                    // an array global unset and then isset-tested: its null is observable, which a native array word
                    // (`[]` is the null buffer) cannot tell from an empty array — a cell holds both
                    $cells[$gl[$s]] = true;
                }
            }
        }
        self::$refCellGlobals = $cells;
        foreach ($decls as $d) {
            if (isset($cells[$d->cell])) {
                $d->type = Type::cell();
            }
        }
        if ($cells === []) {
            return;
        }
        foreach ($m->functions as $fd) {
            /** @var array<string, bool> $names locals bound to a cell global */
            $names = [];
            /** @var Node[] $stack */
            $stack = [$fd->body];
            /** @var Node[] $recv */
            $recv = [];
            /** @var LoadLocal[] $objs */
            $objs = [];
            while ($stack !== []) {
                $n = \array_pop($stack);
                if ($n instanceof \Compile\Mir\StaticLocalDecl_ && isset($cells[$n->cell])) {
                    $names[$n->name] = true;
                } elseif (($n instanceof \Compile\Mir\PropertyAccess_ || $n instanceof \Compile\Mir\MethodCall_) && $n->object instanceof LoadLocal
                    && $n->object->type->kind !== Type::KIND_OBJ && $n->object->type->kind !== Type::KIND_CELL) {
                    $recv[] = $n;
                    $objs[] = $n->object;
                }
                foreach ($n->children() as $c) {
                    if ($c !== null) {
                        $stack[] = $c;
                    }
                }
            }
            foreach ($recv as $ri => $n) {
                $o = $objs[$ri];
                if (isset($names[$o->name])) {
                    // a receiver read of a cell global the front end typed by a scope that never stores it (`$wp->items` in
                    // main, the object made through `$GLOBALS`): the cell, read per class at run time
                    $o->type = Type::cell();
                    if ($n->type->kind === Type::KIND_UNKNOWN) {
                        $n->type = Type::cell();
                    }
                }
            }
        }
    }

    /**
     * A loop over an array of unknown element class (`foreach (Walk::children($n) as $c)` where the overrides answer
     * typed and cell-element arrays) binds each element boxed by its run-time hint (LowerBuiltins::foreachCell): its
     * reads, and the stores that copy them, are cells.
     */
    private static function cellForeachValues(Node $body): void
    {
        /** @var Node[] $stack */
        $stack = [$body];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x instanceof Foreach_ && !$x->byRef && !$x->bindRef && $x->iterClass === '' && $x->array->type->kind === Type::KIND_ARRAY
                && ($x->array->type->element === null || $x->array->type->element->kind === Type::KIND_UNKNOWN)) {
                /** @var array<string, bool> $names */
                $names = [$x->valueVar => true];
                /** @var Node[] $inner */
                $inner = [$x->body];
                while ($inner !== []) {
                    $y = \array_pop($inner);
                    if ($y instanceof LoadLocal && isset($names[$y->name]) && $y->type->kind === Type::KIND_UNKNOWN) {
                        $y->type = Type::cell();
                    }
                    if ($y instanceof StoreLocal && $y->type->kind === Type::KIND_UNKNOWN && $y->value instanceof LoadLocal && isset($names[$y->value->name])) {
                        $y->type = Type::cell();
                        $y->value->type = Type::cell();
                        $names[$y->name] = true;
                    }
                    foreach ($y->children() as $c) {
                        if ($c !== null) {
                            $inner[] = $c;
                        }
                    }
                }
            }
            foreach ($x->children() as $c) {
                if ($c !== null) {
                    $stack[] = $c;
                }
            }
        }
    }

    /** Type every untyped node under `$n` as a cell ({@see run}: a closure's untyped `$this`). */
    private static function cellifyUnknown(Node $n): void
    {
        /** @var Node[] $stack */
        $stack = [$n];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x->type->kind === Type::KIND_UNKNOWN) {
                $x->type = Type::cell();
            }
            foreach ($x->children() as $c) {
                if ($c !== null) {
                    $stack[] = $c;
                }
            }
        }
    }

    /** An array key as php casts it: a float truncated toward zero, a literal null the empty string (`$null`); any other key as it is. */
    private static function castKey(Node $k, bool $null): Node
    {
        if ($k->type->kind === Type::KIND_FLOAT) {
            return new \Compile\Mir\Cast('int', $k, Type::int_());
        }
        if ($null && $k instanceof \Compile\Mir\NullConst) {
            return new \Compile\Mir\StringConst('', Type::string_());
        }
        return $k;
    }

    /**
     * A function the front end left returning `unknown` whose every return is a cell or null (`static $held; …
     * return $held;`): it returns a cell, and so do the calls to it (their `unknown` had no representation natively).
     */
    public static function unknownReturns(Module $m): void
    {
        /** @var array<string, bool> $cell */
        $cell = [];
        foreach ($m->functions as $fd) {
            if ($fd->returnType->kind !== Type::KIND_UNKNOWN || $fd->isGenerator || $fd->isExtern) {
                continue;
            }
            $ok = false;
            /** @var Node[] $st */
            $st = [$fd->body];
            while ($st !== []) {
                $x = \array_pop($st);
                if ($x instanceof Return_ && $x->value !== null) {
                    $k = $x->value->type->kind;
                    if ($k === Type::KIND_CELL) {
                        $ok = true;
                    } elseif ($k !== Type::KIND_NULL) {
                        $ok = false;
                        break;
                    }
                }
                foreach ($x->children() as $c) {
                    if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                        $st[] = $c;
                    }
                }
            }
            if ($ok && $st === []) {
                $fd->returnType = Type::cell();
                $cell[$fd->name] = true;
            }
        }
        if ($cell === []) {
            return;
        }
        foreach ($m->functions as $fd) {
            /** @var Node[] $st */
            $st = [$fd->body];
            while ($st !== []) {
                $x = \array_pop($st);
                if ($x instanceof \Compile\Mir\Call && isset($cell[$x->function]) && $x->type->kind === Type::KIND_UNKNOWN) {
                    $x->type = Type::cell();
                }
                foreach ($x->children() as $c) {
                    if ($c !== null) {
                        $st[] = $c;
                    }
                }
            }
        }
    }

    /**
     * A local the front end types `cell` at some nodes and `unknown` at others: `Type::unionWith` keeps a cell joined
     * with a scalar `unknown` (`static $c; if (!isset($c)) { $c = 10; } $c = $c + 1;`). Natively an unknown value has
     * no representation, the cell one does: the local's unknown nodes take the cell, and so do the arithmetic nodes
     * over it and the stores of their results, to a fixpoint.
     */
    public static function cellJoinedLocals(\Compile\Mir\FunctionDef $fd): void
    {
        /** @var array<string, bool> $names */
        $names = [];
        /** @var Node[] $stack */
        $stack = [$fd->body];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if (($x instanceof StoreLocal || $x instanceof LoadLocal || $x instanceof \Compile\Mir\StaticLocalDecl_) && $x->type->kind === Type::KIND_CELL) {
                $names[$x->name] = true;
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $stack[] = $c;
                }
            }
        }
        for ($round = 0; $round < 4 && self::cellJoinStep($fd->body, $names); $round++) {
        }
    }

    /** One post-order pass of {@see cellJoinedLocals}; true when a node was retyped. @param array<string, bool> $names */
    private static function cellJoinStep(Node $n, array &$names): bool
    {
        $changed = false;
        foreach ($n->children() as $c) {
            if ($c !== null && !($c instanceof \Compile\Mir\Closure_) && self::cellJoinStep($c, $names)) {
                $changed = true;
            }
        }
        if ($n->type->kind !== Type::KIND_UNKNOWN) {
            return $changed;
        }
        if (($n instanceof LoadLocal || $n instanceof StoreLocal) && isset($names[$n->name])) {
            $n->type = Type::cell();
            return true;
        }
        if (($n instanceof \Compile\Mir\Add || $n instanceof \Compile\Mir\Sub || $n instanceof \Compile\Mir\Mul)
            && ($n->left->type->kind === Type::KIND_CELL || $n->right->type->kind === Type::KIND_CELL)) {
            $n->type = Type::cell();
            return true;
        }
        if ($n instanceof StoreLocal && ($n->value->type->kind === Type::KIND_CELL || $n->value->kind === Node::KIND_NULL_CONST)) {
            // (a null into an `unknown` local: the null cell)
            $n->type = Type::cell();
            $names[$n->name] = true;
            return true;
        }
        return $changed;
    }

    /**
     * `static $t;` / `static $t = null;` the front end types `int` (the null rides the slot's zero) while every store
     * puts one object / array class in it: the static, and its reads, take the stores' class — an object /
     * array slot holds null as its zero word (a string static stays: 0 is no string).
     */
    /**
     * A read-only parameter declared as a shape whose fields typed the buffer (`array{name: string, hits: int}`,
     * `array{get: ?string}` as `assoc[string, string]`): the shape is a docblock claim, so the argument keeps its own
     * buffer (a cell one) and each field read checks its claim ({@see Lower::shapeGuard}), as EmitLlvm does. Converting
     * the whole argument at the call answered the wrong error (the argument's, not the field's), read a null field as
     * its class's zero, and converted a field nothing reads. A shape inside a container parameter
     * (`array<int, array{0:int,1:int}>`) erases the same way when the container is only walked by a value foreach:
     * the container takes erased elements, the foreach value var takes the erased shape.
     */
    private static function shapeParams(\Compile\Mir\FunctionDef $fd): void
    {
        /** @var array<string, Type> $erase */
        $erase = [];
        /** @var array<string, Type> $orig */
        $orig = [];
        foreach ($fd->params as $p) {
            $e = $p->byRef || $p->variadic ? null : self::shapeErased($p->type);
            if ($e !== null) {
                $erase[$p->name] = $e;
                $orig[$p->name] = $p->type;
            }
        }
        if ($erase === []) {
            return;
        }
        /** @var array<string, LoadLocal[]> $loads */
        $loads = [];
        /** @var array<string, bool> $written locals stored, unset, walked by reference or bound as a foreach key */
        $written = [];
        /** @var array<string, int> $binds value foreaches binding each local */
        $binds = [];
        /** @var array<int, \Compile\Mir\Foreach_> $walks value foreaches over a local (spl_object_id of the array load) */
        $walks = [];
        /** @var \Compile\Mir\ArrayAccess_[] $fields */
        $fields = [];
        /** @var array<int, bool> $memOps loads a memory op names (spl_object_id): no read of the value */
        $memOps = [];
        /** @var array<string, bool> $kept locals whose whole value is stored, returned or captured: the holder was typed
         *  with the shape's element, so the buffer must really have it */
        $kept = [];
        /** @var Node[] $st */
        $st = [$fd->body];
        while ($st !== []) {
            $x = \array_pop($st);
            $k = $x->kind;
            if ($k === Node::KIND_ARRAY_LIT || $k === Node::KIND_STORE_LOCAL || $k === Node::KIND_STORE_ELEMENT
                || $k === Node::KIND_STORE_PROPERTY || $k === Node::KIND_STORE_STATIC_PROP || $k === Node::KIND_RETURN
                || $k === Node::KIND_CLOSURE) {
                $holders = $x->children();
                if ($x instanceof \Compile\Mir\ArrayLit) {
                    foreach ($x->elements as $el) { $holders[] = $el->value; }
                }
                foreach ($holders as $c) {
                    if ($c instanceof LoadLocal) { $kept[$c->name] = true; }
                }
            }
            if ($x instanceof StoreLocal) {
                $written[$x->name] = true;
            } elseif ($x instanceof \Compile\Mir\Unset_) {
                foreach ($x->targets as $t) {
                    while ($t instanceof \Compile\Mir\ArrayAccess_) {
                        $t = $t->array;
                    }
                    if ($t instanceof LoadLocal) {
                        $written[$t->name] = true;
                    }
                }
            } elseif ($x instanceof \Compile\Mir\Foreach_) {
                if ($x->keyVar !== null) {
                    $written[$x->keyVar] = true;
                }
                if ($x->byRef) {
                    $written[$x->valueVar] = true;
                    if ($x->array instanceof LoadLocal) {
                        $written[$x->array->name] = true;
                    }
                } else {
                    $binds[$x->valueVar] = ($binds[$x->valueVar] ?? 0) + 1;
                    if ($x->array instanceof LoadLocal) {
                        $walks[\spl_object_id($x->array)] = $x;
                    }
                }
            }
            if ($x instanceof \Compile\Mir\StoreElement || ($x instanceof \Compile\Mir\ArrayAccess_ && $x->refStored)) {
                $b = $x->array;
                while ($b instanceof \Compile\Mir\ArrayAccess_) {
                    $b = $b->array;
                }
                if ($b instanceof LoadLocal) {
                    $written[$b->name] = true;
                }
            }
            if ($x instanceof LoadLocal) {
                $loads[$x->name][] = $x;
            }
            if ($x instanceof \Compile\Mir\MemoryOp_ && $x->target !== null) {
                $memOps[\spl_object_id($x->target)] = true;
            }
            if ($x instanceof \Compile\Mir\ArrayAccess_ && $x->shapeCheck !== 0 && $x->array instanceof LoadLocal) {
                $fields[] = $x;
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $st[] = $c;
                }
            }
        }
        foreach (\array_keys($erase) as $nm) {
            if (isset($written[$nm]) || isset($binds[$nm])) {
                unset($erase[$nm]);
            }
        }
        // a value foreach over an erased container binds its erased element (a var only that foreach binds)
        /** @var array<string, string> $from value var → the container local it walks */
        $from = [];
        $grew = true;
        while ($grew) {
            $grew = false;
            foreach ($walks as $fe) {
                $src = $fe->array instanceof LoadLocal ? $fe->array->name : '';
                $v = $fe->valueVar;
                if (!isset($erase[$src]) || isset($erase[$v]) || isset($written[$v]) || ($binds[$v] ?? 0) !== 1
                    || $orig[$src]->isShape() || $erase[$src]->element === null || $orig[$src]->element === null) {
                    continue;
                }
                $erase[$v] = $erase[$src]->element;
                $orig[$v] = $orig[$src]->element;
                $from[$v] = $src;
                $grew = true;
            }
        }
        // a container that is not itself a shape keeps erased elements only while every read of it is such a walk
        $dropped = true;
        while ($dropped) {
            $dropped = false;
            foreach (\array_keys($erase) as $nm) {
                $bad = isset($from[$nm]) && !isset($erase[$from[$nm]]);
                if (!$bad) {
                    // a shape: any read but a foreach walk (its value var keeps the field-blind element)
                    $shape = $orig[$nm]->isShape();
                    $bad = $shape && isset($kept[$nm]);
                    foreach ($loads[$nm] ?? [] as $l) {
                        if (isset($memOps[\spl_object_id($l)])) {
                            continue;
                        }
                        $fe = $walks[\spl_object_id($l)] ?? null;
                        if ($shape ? $fe !== null : ($fe === null || !isset($erase[$fe->valueVar]))) {
                            $bad = true;
                            break;
                        }
                    }
                }
                if ($bad) {
                    unset($erase[$nm]);
                    $dropped = true;
                }
            }
        }
        if ($erase === []) {
            return;
        }
        foreach ($fields as $x) {
            $nm = $x->array instanceof LoadLocal ? $x->array->name : '';
            if (isset($erase[$nm])) {
                self::$shapeWhere[self::note($x)] = $orig[$nm]->phpString();
            }
        }
        foreach ($fd->params as $p) {
            if (isset($erase[$p->name])) {
                $p->type = $erase[$p->name];
            }
        }
        foreach ($erase as $nm => $t) {
            foreach ($loads[$nm] ?? [] as $l) {
                $l->type = $t;
            }
        }
    }

    /** `$t` with every shape whose fields typed its buffer read as the erased buffer (cell elements); null when none. */
    private static function shapeErased(Type $t): ?Type
    {
        if (!$t->isArray() || $t->element === null || $t->element->kind === Type::KIND_CELL) {
            return null;
        }
        if ($t->isShape() && $t->declared) {
            return $t->isAssoc() ? Type::assoc(Type::string_(), Type::cell()) : Type::vec(Type::cell());
        }
        $e = self::shapeErased($t->element);
        return $e === null ? null : $t->withElement($e);
    }

    /**
     * A read the front end left untyped of a local every store types an object (`$e ?? 'none'` past a catch that
     * rethrows, a `$$name` arm naming such a catch variable): no store reaches it, so php reads null; the slot's own
     * class, whose word is the null object there.
     */
    private static function undefinedObjReads(\Compile\Mir\FunctionDef $fd): void
    {
        /** @var array<string, ?Type> $stored a parameter is bound by the call, not by a store */
        $stored = [];
        foreach ($fd->params as $p) {
            $stored[$p->name] = null;
        }
        /** @var LoadLocal[] $loads */
        $loads = [];
        /** @var Node[] $st */
        $st = [$fd->body];
        while ($st !== []) {
            $x = \array_pop($st);
            if ($x instanceof StoreLocal) {
                $prev = $stored[$x->name] ?? false;
                $stored[$x->name] = $x->type->kind === Type::KIND_OBJ && ($prev === false || ($prev !== null && $prev->toString() === $x->type->toString())) ? $x->type : null;
            } elseif ($x instanceof LoadLocal && $x->type->kind === Type::KIND_UNKNOWN) {
                $loads[] = $x;
            } elseif ($x instanceof LoadLocal && $x->type->kind !== Type::KIND_OBJ) {
                // (a name read as another class somewhere is bound some other way too: left alone)
                $stored[$x->name] = null;
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $st[] = $c;
                }
            }
        }
        foreach ($loads as $l) {
            if (($stored[$l->name] ?? null) !== null) {
                $l->type = $stored[$l->name];
            }
        }
    }

    private static function nullStatics(Node $body): void
    {
        /** @var array<string, \Compile\Mir\StaticLocalDecl_> $decls */
        $decls = [];
        /** @var array<string, ?Type> $stored */
        $stored = [];
        /** @var LoadLocal[] $loads */
        $loads = [];
        /** @var array<string, bool> $bumped locals an `++` / `--` writes */
        $bumped = [];
        /** @var Node[] $st */
        $st = [$body];
        while ($st !== []) {
            $x = \array_pop($st);
            if ($x instanceof \Compile\Mir\StaticLocalDecl_ && $x->type->kind === Type::KIND_INT && ($x->init === null || $x->init->kind === Node::KIND_NULL_CONST)) {
                $decls[$x->name] = $x;
            } elseif ($x instanceof StoreLocal) {
                $prev = $stored[$x->name] ?? false;
                $stored[$x->name] = $prev === false || ($prev !== null && $prev->toString() === $x->type->toString()) ? $x->type : null;
            } elseif ($x instanceof \Compile\Mir\IncDec) {
                $bumped[$x->name] = true;
            } elseif ($x instanceof LoadLocal) {
                $loads[] = $x;
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $st[] = $c;
                }
            }
        }
        foreach ($decls as $name => $d) {
            if (!\array_key_exists($name, $stored) && !isset($bumped[$name]) && \str_contains($d->cell, '__sl_')) {
                // never stored (`static $u = null; return $u;`): it only ever holds null, which an int slot cannot say
                $t = Type::cell();
                $d->type = $t;
                foreach ($loads as $l) {
                    if ($l->name === $name && $l->type->kind === Type::KIND_INT) {
                        $l->type = $t;
                    }
                }
                continue;
            }
            $t = $stored[$name] ?? null;
            if ($t === null ||!\in_array($t->kind, [Type::KIND_OBJ, Type::KIND_ARRAY], true) || $t->isShape()) {
                continue;
            }
            $d->type = $t;
            foreach ($loads as $l) {
                if ($l->name === $name && $l->type->kind === Type::KIND_INT) {
                    $l->type = $t;
                }
            }
        }
    }

    /**
     * `$o?->p ?? d`: the front end lowers the nullsafe chain to `$t = $o; $t === null ? null : $t->p`, and the memory
     * passes spill it to a `__fb_` local the `??` reads. php reads `p` quietly (isset semantics) all the same, so the
     * chain's property reads are recorded in {@see $quietReads}.
     */
    private static function quietNullsafe(Node $body): void
    {
        /** @var array<string, bool> $fb */
        $fb = [];
        /** @var StoreLocal[] $stores */
        $stores = [];
        /** @var Node[] $stack */
        $stack = [$body];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if (($x instanceof \Compile\Mir\NullCoalesce_ || $x instanceof \Compile\Mir\Isset_) && $x->children() !== []) {
                foreach ($x instanceof \Compile\Mir\Isset_ ? $x->children() : [$x->children()[0]] as $l) {
                    // (the root of an element chain: `isset($this->undeclared[$k])` spilled the property to a `__fb_`)
                    while ($l instanceof \Compile\Mir\ArrayAccess_) {
                        $l = $l->array;
                    }
                    if (($l instanceof LoadLocal || $l instanceof StoreLocal) && \str_starts_with($l->name, '__fb_')) {
                        $fb[$l->name] = true;
                    }
                }
            }
            if ($x instanceof StoreLocal && \str_starts_with($x->name, '__fb_')
                && ($x->value instanceof \Compile\Mir\Ternary || $x->value instanceof \Compile\Mir\PropertyAccess_)) {
                $stores[] = $x;
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $stack[] = $c;
                }
            }
        }
        foreach ($stores as $st) {
            if (!isset($fb[$st->name])) {
                continue;
            }
            /** @var Node[] $arms */
            $arms = [$st->value];
            while ($arms !== []) {
                $t = \array_pop($arms);
                if ($t instanceof \Compile\Mir\Ternary) {
                    $arms[] = $t->else_;
                    if ($t->then !== null) {
                        $arms[] = $t->then;
                    }
                } elseif ($t instanceof \Compile\Mir\PropertyAccess_ && ($t === $st->value || ($t->object instanceof LoadLocal && \str_starts_with($t->object->name, '__ns_')))) {
                    self::$quietReads[self::note($t)] = true;
                }
            }
        }
    }

    /**
     * A local only ever assigned `[]` (element `unknown`: no evidence) whose other reads the front end types with one
     * element class (`$hits = []` filled by a by-ref callee's `int[]` and by `$hits[] = $k` in a loop: the loop body
     * reads it `vec[unknown]`, the code after the loop `vec[int]`). Natively an unknown element is a cell, so the two
     * readings disagree on the buffer; every unknown-element node of the local takes the one class.
     */
    private static function unknownElemLocals(\Compile\Mir\FunctionDef $fd): void
    {
        /** @var array<string, bool> $params */
        $params = [];
        foreach ($fd->params as $p) {
            $params[$p->name] = true;
        }
        /** @var array<string, bool> $bad */
        $bad = [];
        /** @var array<string, Type> $one */
        $one = [];
        /** @var array<string, Node[]> $unk */
        $unk = [];
        /** @var Node[] $stack */
        $stack = [$fd->body];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x instanceof StoreLocal && !($x->value instanceof ArrayLit && $x->value->elements === [])) {
                $bad[$x->name] = true;
            }
            if (($x instanceof StoreLocal || $x instanceof LoadLocal) && !isset($params[$x->name])) {
                $t = $x->type;
                if (!$t->isArray() || $t->isShape() || $t->element === null) {
                    $bad[$x->name] = true;
                } elseif ($t->element->kind === Type::KIND_UNKNOWN) {
                    $unk[$x->name][] = $x;
                } elseif (isset($one[$x->name]) && $one[$x->name]->toString() !== $t->toString()) {
                    $bad[$x->name] = true;
                } else {
                    $one[$x->name] = $t;
                }
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $stack[] = $c;
                }
            }
        }
        foreach ($unk as $name => $nodes) {
            if (isset($bad[$name]) || !isset($one[$name])) {
                continue;
            }
            foreach ($nodes as $x) {
                $x->type = $one[$name];
                if ($x instanceof StoreLocal) {
                    $x->value->type = $one[$name];
                }
            }
        }
    }

    /** @return array<string, bool> locals some store in `$n` types as an array of cells and another as an array of one class */
    private static function mixedElemLocals(Node $n): array
    {
        /** @var array<string, bool> $cellArr */
        $cellArr = [];
        /** @var array<string, bool> $typedArr */
        $typedArr = [];
        /** @var Node[] $stack */
        $stack = [$n];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x instanceof StoreLocal && $x->type->isArray() && !$x->type->isShape() && !($x->value instanceof ArrayLit && $x->value->elements === [])) {
                $el = $x->type->element;
                if ($el === null || $el->kind === Type::KIND_CELL || $el->kind === Type::KIND_UNKNOWN) {
                    $cellArr[$x->name] = true;
                } else {
                    $typedArr[$x->name] = true;
                }
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $stack[] = $c;
                }
            }
        }
        return \array_intersect_key($cellArr, $typedArr);
    }

    /** @return array<string, bool> locals some store or loop binding in `$n` types as a cell (closures are their own functions) */
    private static function cellStores(Node $n): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        /** @var Node[] $stack */
        $stack = [$n];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x instanceof StoreLocal && $x->type->kind === Type::KIND_CELL) {
                $out[$x->name] = true;
            }
            if ($x instanceof Foreach_ && !$x->byRef && $x->iterClass === '' && $x->array->type->isArray() && ($x->array->type->element?->kind ?? Type::KIND_CELL) === Type::KIND_CELL) {
                // a loop elsewhere in the function binds the same name to cells
                $out[$x->valueVar] = true;
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $stack[] = $c;
                }
            }
        }
        return $out;
    }

    /** @return array<string, Type> locals some store in `$n` types as an array: the first such type (closures are their own functions) */
    /**
     * @param array<string, Type> $ptr out: locals some store types `null` and every other store one string / object type
     * @return array<string, bool> locals of `$fd` every store types `null` (no parameter of that name)
     */
    private static function nullLocals(\Compile\Mir\FunctionDef $fd, array &$ptr): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        /** @var array<string, bool> $other */
        $other = [];
        /** @var array<string, Type> $types */
        $types = [];
        foreach ($fd->params as $p) {
            $other[$p->name] = true;
        }
        /** @var Node[] $stack */
        $stack = [$fd->body];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x instanceof StoreLocal) {
                if ($x->type->kind === Type::KIND_NULL) {
                    $out[$x->name] = true;
                } else {
                    $other[$x->name] = true;
                    $k = $x->type->kind;
                    $ok = ($k === Type::KIND_STRING || ($k === Type::KIND_OBJ && $x->type->class !== 'Ffi\\Ptr')) && (!isset($types[$x->name]) || $types[$x->name]->toString() === $x->type->toString());
                    $types[$x->name] = $ok ? $x->type : Type::cell();
                }
            }
            if ($x instanceof Foreach_) {
                $other[$x->valueVar] = true;
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $stack[] = $c;
                }
            }
        }
        foreach ($types as $nm => $t) {
            if (isset($out[$nm]) && $t->kind !== Type::KIND_CELL) {
                $ptr[$nm] = $t;
            }
        }
        foreach ($other as $nm => $_) {
            unset($out[$nm]);
        }
        return $out;
    }

    /**
     * Locals of `$fd` some store types as an array and some store sets to null (a `null` constant): not a
     * parameter, not captured by a closure, not a by-ref argument / foreach variable (those keep the array slot).
     * @param array<string, \Compile\Mir\FunctionDef> $fns
     * @param array<string, Type> $arrayLocals
     * @return array<string, bool>
     */
    private static function nullArrayLocals(array $fns, \Compile\Mir\FunctionDef $fd, array $arrayLocals): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        /** @var array<string, bool> $skip */
        $skip = [];
        foreach ($fd->params as $p) {
            $skip[$p->name] = true;
        }
        /** @var Node[] $stack */
        $stack = [$fd->body];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x instanceof StoreLocal && $x->value->kind === Node::KIND_NULL_CONST && isset($arrayLocals[$x->name])) {
                $out[$x->name] = true;
            }
            if ($x instanceof \Compile\Mir\Call || $x instanceof \Compile\Mir\MethodCall_ || $x instanceof \Compile\Mir\StaticCall_
                || $x instanceof \Compile\Mir\NewObj || $x instanceof \Compile\Mir\Invoke_) {
                // a variable argument a callee may take by reference (`$w = null; stream_select($r, $w, …)`, a
                // `#[RefOut]` out array): its by-ref conversion owns the slot's representation
                // (a `new C(...)`: C's own constructor, when it declares one — `new MatchArm_($conds, …)` with `$conds = null`
                // on the default arm kept the local an array slot, the null its empty buffer). ponytail: an inherited
                // constructor is not looked up: its arguments stay skipped
                $callee = $x instanceof \Compile\Mir\Call ? ($fns[$x->function] ?? null)
                    : ($x instanceof \Compile\Mir\NewObj ? ($fns[\ltrim($x->class, '\\') . '____construct'] ?? null) : null);
                $meth = $x instanceof \Compile\Mir\MethodCall_ || $x instanceof \Compile\Mir\StaticCall_ ? \strtolower($x->method) : '';
                foreach ($x->args as $i => $a) {
                    $byVal = $callee !== null ? ($callee->params[$i] ?? null)?->byRef === false
                        : ($x instanceof \Compile\Mir\Call && !\in_array(\strtolower($x->function), \Compile\Mir\Passes\NarrowScalarGuards::BYREF_BUILTINS, true))
                            || ($meth !== '' && !isset(self::$methodRefArgs[$meth][$i]));
                    if ($a instanceof LoadLocal && !$byVal) {
                        $skip[$a->name] = true;
                    }
                }
            }
            if ($x instanceof Foreach_) {
                $skip[$x->valueVar] = true;
                if ($x->keyVar !== null) {
                    $skip[$x->keyVar] = true;
                }
            }
            if ($x instanceof \Compile\Mir\Closure_) {
                foreach ($x->captures as $c) {
                    if ($c instanceof LoadLocal) {
                        $skip[$c->name] = true;
                    }
                }
                continue;
            }
            if ($x instanceof \Compile\Mir\RefAlias_) {
                $skip[$x->target] = true;
                $skip[$x->source] = true;
            } elseif ($x instanceof \Compile\Mir\RefBind_ || $x instanceof \Compile\Mir\RefAddr_) {
                $skip[$x->target] = true;
            } elseif ($x instanceof \Compile\Mir\RefCell_ && $x->refSource instanceof LoadLocal) {
                $skip[$x->refSource->name] = true;
            }
            foreach ($x->children() as $c) {
                if ($c !== null) {
                    $stack[] = $c;
                }
            }
        }
        $out = \array_diff_key($out, $skip);
        if ($out === []) {
            return $out;
        }
        // only where the null can be READ: a load after the null store, or in a loop around it (`$x = null` that only
        // releases the array keeps the array slot)
        /** @var array<int, array{0: string, 1: bool, 2: int[]}> $ev */
        $ev = [];
        self::nullEvents($fd->body, $out, [], $ev);
        /** @var array<string, bool> $seen */
        $seen = [];
        foreach ($ev as $i => [$name, $isStore, $loops]) {
            if (!$isStore) {
                continue;
            }
            foreach ($ev as $j => [$n2, $st2, $loops2]) {
                if ($n2 === $name && !$st2 && ($j > $i || \array_intersect($loops, $loops2) !== [])) {
                    $seen[$name] = true;
                    break;
                }
            }
        }
        return $seen;
    }

    /**
     * In evaluation order: the null stores (`[name, true, loops]`) and the loads (`[name, false, loops]`) of `$names`,
     * `loops` the loops around each.
     * @param array<string, bool> $names
     * @param int[] $loops
     * @param array<int, array{0: string, 1: bool, 2: int[]}> $ev
     */
    private static function nullEvents(Node $n, array $names, array $loops, array &$ev): void
    {
        if ($n instanceof \Compile\Mir\Closure_ || $n instanceof \Compile\Mir\MemoryOp_) {
            // (an ownership op's target is no read)
            return;
        }
        if ($n instanceof \Compile\Mir\While_ || $n instanceof Foreach_ || $n instanceof \Compile\Mir\For_ || $n instanceof \Compile\Mir\DoWhile_) {
            $loops[] = \spl_object_id($n);
        }
        foreach ($n->children() as $c) {
            if ($c !== null) {
                self::nullEvents($c, $names, $loops, $ev);
            }
        }
        if ($n instanceof LoadLocal && isset($names[$n->name])) {
            $ev[] = [$n->name, false, $loops];
        } elseif ($n instanceof StoreLocal && isset($names[$n->name]) && $n->value->kind === Node::KIND_NULL_CONST) {
            $ev[] = [$n->name, true, $loops];
        }
    }

    /** @return array<string, Type> local → the type of its first array store under `$n` */
    private static function arrayLocals(Node $n): array
    {
        /** @var array<string, Type> $out */
        $out = [];
        /** @var Node[] $stack */
        $stack = [$n];
        while ($stack !== []) {
            $x = \array_pop($stack);
            if ($x instanceof StoreLocal && $x->type->isArray() && !isset($out[$x->name])) {
                $out[$x->name] = $x->type;
            }
            foreach ($x->children() as $c) {
                if ($c !== null && !($c instanceof \Compile\Mir\Closure_)) {
                    $stack[] = $c;
                }
            }
        }
        return $out;
    }

    /**
     * The string literals a closure's capture `$name` holds: its creating function's stores into the captured local
     * (`$cls = 'PDO'; function () use ($cls) { new $cls(…); }`).
     * @return string[]
     */
    private static function capturedStrings(\Compile\Mir\Module $m, \Compile\Mir\FunctionDef $fd, string $name): array
    {
        if (!\str_starts_with($fd->name, '__closure_') || !\ctype_digit(\substr($fd->name, 10))) {
            return [];
        }
        $id = (int)\substr($fd->name, 10);
        $at = -1;
        foreach ($fd->params as $i => $p) {
            if ($p->name === $name) {
                $at = $i;
            }
        }
        if ($at < 0) {
            return [];
        }
        foreach ($m->functions as $pf) {
            /** @var Node[] $stack */
            $stack = [$pf->body];
            while ($stack !== []) {
                $x = \array_pop($stack);
                if ($x instanceof \Compile\Mir\Closure_ && $x->id === $id) {
                    $cap = $x->captures[$at] ?? null;
                    return $cap instanceof LoadLocal ? self::stringStores($pf->body, $cap->name) : [];
                }
                foreach (\Compile\Mir\Walk::children($x) as $c) {
                    $stack[] = $c;
                }
            }
        }
        return [];
    }

    /**
     * Literal strings the callers of `$fd` pass for its parameter `$name` (PDOStatement::makeObject('stdClass', …)): a
     * direct / resolved-method call's argument, or an arm of a conditional there.
     * @return string[]
     */
    private static function paramStrings(\Compile\Mir\Module $m, \Compile\Mir\FunctionDef $fd, string $name): array
    {
        $at = -1;
        foreach ($fd->params as $i => $p) {
            if ($p->name === $name) {
                $at = $i;
            }
        }
        if ($at < 0) {
            return [];
        }
        $cut = \strrpos($fd->name, '__');
        $meth = $cut !== false && $cut > 0 && ($fd->params[0]->name ?? '') === 'this' ? \substr($fd->name, $cut + 2) : '';
        /** @var string[] $out */
        $out = [];
        foreach ($m->functions as $pf) {
            /** @var Node[] $stack */
            $stack = [$pf->body];
            while ($stack !== []) {
                $x = \array_pop($stack);
                $arg = null;
                if ($x instanceof \Compile\Mir\Call && $x->function === $fd->name) {
                    $arg = $x->args[$at] ?? null;
                } elseif ($meth !== '' && $x instanceof \Compile\Mir\MethodCall_ && \strcasecmp($x->method, $meth) === 0) {
                    $arg = $x->args[$at - 1] ?? null;
                }
                foreach ($arg instanceof \Compile\Mir\Ternary ? [$arg->then, $arg->else_] : [$arg] as $v) {
                    if ($v instanceof \Compile\Mir\StringConst) {
                        $out[] = $v->value;
                    }
                }
                foreach (\Compile\Mir\Walk::children($x) as $c) {
                    if ($c !== null) {
                        $stack[] = $c;
                    }
                }
            }
        }
        return $out;
    }

    /** @return string[] the string literals stored into local `$name` under `$n` */
    private static function stringStores(Node $n, string $name): array
    {
        /** @var string[] $out */
        $out = [];
        if ($n instanceof StoreLocal && $n->name === $name && $n->value instanceof \Compile\Mir\StringConst) {
            $out[] = $n->value->value;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($c !== null) {
                foreach (self::stringStores($c, $name) as $s) {
                    $out[] = $s;
                }
            }
        }
        return $out;
    }

    /** `is_string($x)` / `is_array` / `is_int` / `is_float` / `is_bool` / `is_object` (or its negation) of a local typed as another scalar or array: false (true negated); null otherwise. */
    private static function knownTest(Node $c): ?bool
    {
        if ($c instanceof \Compile\Mir\Not_) {
            $r = self::knownTest($c->operand);
            return $r === null ? null : !$r;
        }
        if (!($c instanceof \Compile\Mir\Call) || \count($c->args) !== 1 || !($c->args[0] instanceof LoadLocal)) {
            return null;
        }
        $have = [Type::KIND_INT => 'is_int', Type::KIND_FLOAT => 'is_float', Type::KIND_STRING => 'is_string', Type::KIND_BOOL => 'is_bool', Type::KIND_ARRAY => 'is_array'];
        $k = $c->args[0]->type->kind;
        if (isset($have[$k]) && $c->function === 'is_object') {
            // a scalar / array local (or its null) is no object: `$cls::X` tests `is_object($cls)` on a string
            return false;
        }
        if (!isset($have[$k]) || !\in_array($c->function, $have, true)) {
            return null;
        }
        // only the impossible answer: a `string` / `array` local may still hold null (`?string`, `?array` lower so)
        return $have[$k] === $c->function ? null : false;
    }

    /** `is_a($x, 'C')` (no class-string subject) naming a class or interface the program does not declare. */
    private static function undeclaredIsA(Module $m, Node $c): bool
    {
        if (!($c instanceof \Compile\Mir\Call) || $c->function !== 'is_a' || \count($c->args) !== 2 || !($c->args[1] instanceof \Compile\Mir\StringConst)) {
            return false;
        }
        $cls = \ltrim($c->args[1]->value, '\\');
        foreach ($m->classes as $name => $_) {
            if (\strcasecmp((string)$name, $cls) === 0) {
                return false;
            }
        }
        foreach ($m->interfaceNames as $k => $v) {
            if (\strcasecmp(\is_string($v) ? $v : (string)$k, $cls) === 0) {
                return false;
            }
        }
        return true;
    }

    private static function closureLike(Type $t): bool
    {
        if ($t->kind === Type::KIND_CLOSURE) {
            return true;
        }
        if ($t->kind === Type::KIND_UNION) {
            foreach ($t->atoms as $a) {
                if ($a->kind === Type::KIND_CLOSURE || Type::isClosureLike($a)) {
                    return true;
                }
            }
        }
        return false;
    }
}
