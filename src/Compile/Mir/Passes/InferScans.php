<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\StringConst;
use Compile\Mir\Walk;
use Compile\Mir\Spread_;
use Compile\Mir\Block;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
use Compile\Mir\FunctionDef;
use Compile\Mir\Foreach_;
use Compile\Mir\For_;
use Compile\Mir\DoWhile_;
use Compile\Mir\IncDec;
use Compile\Mir\StaticProp_;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\Isset_;
use Compile\Mir\Unset_;
use Compile\Mir\ClassName_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RefBind_;
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\MirCatch;
use Compile\Mir\Ternary;
use Compile\Mir\Switch_;
use Compile\Mir\SwitchArm_;
use Compile\Mir\Match_;
use Compile\Mir\MatchArm_;
use Compile\Mir\If_;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\Mod;
use Compile\Mir\IntConst;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\Pass;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\While_;

/**
 * Whole-module pre-scans that build the per-local and per-property flag maps
 * inference reads (assoc locals, cell keys, float locals, …).
 *
 * A trait on the one {@see InferTypes} host — split by concern so a reader opens
 * the file for the thing they are looking at. State stays on the host.
 */
trait InferScans
{
    /**
     * Find every class property that is string-keyed (`$obj->prop[$k]=v`)
     * and retype it assoc[string, V] in its ClassDef. Runs once over the
     * whole module before per-function inference.
     */
    /**
     * Retype one class property, and SAY SO.
     *
     * Every scan that moves a property type goes through here, because the
     * change has to reach the functions that read it: inference travels along
     * properties as well as calls, and nothing modelled that. `Sig::libsFromJson`,
     * `Exception::getTrace`, `array_reverse` and `array_pad` narrowed only after a
     * full re-inference for exactly this reason.
     *
     * Answers whether the slot's type actually CHANGED — what a scan's
     * "changed" must mean, or its driver re-infers the module for nothing.
     */
    /** 's' string-keyed, 'c' cell-keyed, 'v' a list: what a refinement must keep. */
    private static function keyShapeOf(Type $t): string
    {
        if ($t->isAssoc()) { return 's'; }
        return ($t->key !== null && $t->key->kind === Type::KIND_CELL) ? 'c' : 'v';
    }

    /** The class that declares `$cd`'s property `$prop`. */
    private function propDeclarer(\Compile\Mir\ClassDef $cd, string $prop): string
    {
        $d = $cd->propertyMeta[$prop]->declaringClass ?? '';
        return $d === '' ? $cd->name : $d;
    }

    private function setPropType(\Compile\Mir\ClassDef $cd, string $prop, Type $t): bool
    {
        // Only a DECLARED property has a slot to type. An undeclared one lives
        // in the dynamic bag and reads back as a cell; a type invented for it
        // from a store or a getter made the read skip the bag's boxing — a
        // SIGSEGV on `return $this->data['visible']`.
        if (!\in_array($prop, $cd->propertyNames, true)) { return false; }
        $cur = $cd->propertyTypes[$prop] ?? null;
        if ($cur !== null && $cur->isArray() && $t->isArray() && ($cur->element->kind ?? Type::KIND_UNKNOWN) !== Type::KIND_UNKNOWN
            && \Compile\Native\NativeLib::$linked && isset(\Compile\Native\NativeLib::$classes[$this->propDeclarer($cd, $prop)])) {
            // a linked library's code reads the slot by the element type its `.sig` states: the program's stores do not change it
            $t = $t->key !== null ? Type::assoc($t->key, $cur->element) : Type::vec($cur->element);
        }
        if ($cur !== null && $cur->exactString() === $t->exactString()) { return false; }
        $cd->propertyTypes[$prop] = $t;
        $this->retypedProps[$prop] = true;
        $this->rescanProps[$prop] = true;
        $this->setInheritedPropType($cd, $prop, $t);
        if ($this->ctx !== null) { $this->ctx->changes->addProp($prop); }
        return true;
    }

    /**
     * An inherited property is ONE slot seen through several classes, and each
     * ClassDef carries its own copy of the slot's type. A WIDENING to cells
     * found through one class (the `$this->j = $j` store in the parent's
     * method, keyed by the parent) must reach every class sharing the slot, or
     * a read through the subclass keeps the old claim: `$sub->set(range(1, 3))`
     * celled `Base::$j` while `array_shift($sub->j)` still read `list<int>`
     * raw. The same slot means the same name at the same ordinal — a
     * redeclared private is not it.
     *
     * Only the cell claim travels, and it is the JOIN: cell is the top of every
     * element repr, so a sibling whose own stores are concrete still reads its
     * words right through the hint. A NARROWING (a ctor arg adopted, an array
     * assign) never does — it is one subclass's evidence, and handed to its
     * siblings the first one's element became everyone's claim: `new B([false,
     * true])` made `A::$x`, filled with floats, read `bool(false)`.
     */
    private function setInheritedPropType(\Compile\Mir\ClassDef $cd, string $prop, Type $t): void
    {
        $tCell = $t->kind === Type::KIND_CELL
            || ($t->isArray() && ($t->element->kind ?? '') === Type::KIND_CELL);
        if (!$tCell) { return; }
        $idx = \array_search($prop, $cd->propertyNames, true);
        if ($idx === false) { return; }
        $bare = $cd->propDisplayName($prop);
        $root = $cd;
        while ($root->parent !== '') {
            $p = $this->classes[$root->parent] ?? null;
            if ($p === null || $p->propDisplayName($p->propertyNames[$idx] ?? '') !== $bare) { break; }
            $root = $p;
        }
        /** @var list<array{0: \Compile\Mir\ClassDef, 1: string}> $sharing */
        $sharing = [];
        // Some class of the slot already holds a BARE cell — a tagged word, not a buffer pointer.
        $bareCell = $t->kind === Type::KIND_CELL;
        foreach ($this->classes as $other) {
            if ($other === $cd) { continue; }
            // A subclass that redeclared the private calls this slot by another name.
            $slot = $other->propertyNames[$idx] ?? '';
            if ($other->propDisplayName($slot) !== $bare) { continue; }
            $c = $other;
            $shares = false;
            while (true) {
                if ($c->name === $root->name) { $shares = true; break; }
                if ($c->parent === '') { break; }
                $up = $this->classes[$c->parent] ?? null;
                if ($up === null) { break; }
                $c = $up;
            }
            if (!$shares) { continue; }
            $sharing[] = [$other, $slot];
            $oc = $other->propertyTypes[$slot] ?? null;
            if ($oc !== null && $oc->kind === Type::KIND_CELL) { $bareCell = true; }
        }
        // One slot, ONE representation. A bare cell (a tagged word) does not agree
        // with a cell-element ARRAY (a raw buffer pointer): Model::$attributes celled
        // through the parent's `setRawAttributes(array $attributes)` while Note kept
        // `vec[cell]`, so Note's class drop released the tagged word as a buffer —
        // every Laravel `/api/notes` request crashed. Once any class of the slot is a
        // bare cell, every class of it is.
        if ($bareCell) {
            $cd->propertyTypes[$prop] = Type::cell();
            foreach ($sharing as [$other, $slot]) { $other->propertyTypes[$slot] = Type::cell(); }
            return;
        }
        foreach ($sharing as [$other, $slot]) {
            $cur = $other->propertyTypes[$slot] ?? null;
            if ($cur !== null && $cur->isArray() && ($cur->element->kind ?? '') === Type::KIND_CELL) { continue; }
            // Keep the sibling's own key shape; only its element joins to cell.
            $other->propertyTypes[$slot] = ($t->isArray() && $cur !== null && $cur->isArray() && $cur->key !== null)
                ? Type::assoc($cur->key, Type::cell())
                : $t;
        }
    }

    private function scanAssocProps(Module $module): bool
    {
        /** @var array<int, array<string, Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[] = $this->extractAssocPropFacts($fn);
        }
        return $this->reduceAssocProps($module, $factsByFn);
    }

    /**
     * Ordered string-keyed property stores of one body: `N|s|Class::prop` → the stored value type,
     * `N|n|Class::prop` → unknown for a nested `$this->p[$k][] = $x`. Reads `$this->localTypes` (set here to the
     * function's params: `isStringKey` / `scanObjClass` read it), so it is not pure: it leaves the map behind.
     * @return array<string, Type>
     */
    private function extractAssocPropFacts(FunctionDef $fn): array
    {
        $facts = [];
        $skip = !$this->bodyHas($fn, Node::KIND_PROPERTY_ACCESS)
            || (!$this->bodyHas($fn, 'se:' . Node::KIND_PROPERTY_ACCESS) && !$this->bodyHas($fn, 'se:' . Node::KIND_ARRAY_ACCESS));
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        // Reuse $this->localTypes (well-typed array<string,Type>) for
        // param lookups so isStringKey / scanObjClass resolve element
        // types under self-host (a bare local map would not).
        $this->localTypes = [];
        foreach ($fn->params as $p) { $this->localTypes[$p->name] = $p->type; }
        $this->scanAssocPropsNode($fn->body, $facts);
        if ($skip) { $this->checkGateSkip('scanAssocProps', $fn, \count($facts)); }
        return $facts;
    }

    /**
     * @param array<int, array<string, Type>> $factsByFn in module order
     */
    private function reduceAssocProps(Module $module, array $factsByFn): bool
    {
        $changed = false;
        /** @var array<string, Type> $assocFound "Class::prop" → value Type, first observation wins */
        $assocFound = [];
        /** @var array<string, bool> $assocNested "Class::prop" first met through a nested store */
        $assocNested = [];
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $vt) {
                $p1 = \strpos($ek, '|');
                $nested = \substr($ek, $p1 + 1, 1) === 'n';
                $key = \substr($ek, $p1 + 3);
                if (isset($assocFound[$key])) { continue; }
                $assocFound[$key] = $vt;
                if ($nested) { $assocNested[$key] = true; }
            }
        }
        foreach ($assocFound as $key => $valType) {
            $cut = \strpos($key, '::');
            if ($cut === false || $cut < 0) { continue; }
            $cls = \substr($key, 0, $cut);
            $prop = \substr($key, $cut + 2, \strlen($key) - $cut - 2);
            $cd = $this->classes[$cls] ?? null;
            if ($cd === null) { continue; }
            $cur = $cd->propertyTypes[$prop] ?? null;
            // Only promote an under-specified array prop (unknown / vec).
            if ($cur !== null
                && $cur->kind !== Type::KIND_UNKNOWN
                && !$cur->isVec()) {
                continue;
            }
            // `$this->p[$name][] = $x`: the stored value is the inner container's element, so only a
            // declared `X[][]` (the docblock's vec of vecs, its keys contradicted by the string key) keeps it
            if (isset($assocNested[$key]) && ($cur === null || !$cur->isVec() || $cur->element === null)) {
                continue;
            }
            if (isset($assocNested[$key])) {
                $valType = $cur->element;
            }
            $v = $valType ?? ($cur !== null && $cur->isVec()
                ? ($cur->element ?? Type::unknown()) : Type::unknown());
            // a slot only ever handed null (`$this->files[$f] = null`, a set) holds null CELLS: `null` is no element repr
            if ($v->kind === Type::KIND_NULL) { $v = Type::cell(); }
            if ($this->setPropType($cd, $prop, Type::assoc(Type::string_(), $v))) { $changed = true; }
        }
        return $changed;
    }

    /**
     * Retype a bare-`array` property (lowered to `unknown`) to the vec /
     * assoc container kind of the constructor argument that initialises it.
     * A `new Foo($vec, ...)` where the promoted param `$vec` is stored into
     * property `vec` reveals the property is a vec even though its `array`
     * hint erased the element type. Without this the prop-store skips the
     * co-owner retain and the caller's local buffer is freed under it.
     */
    /** @var array<string,int> */
    private array $ctorFnIdx = [];

    private function scanCtorPropContainers(Module $module): bool
    {
        $this->ctorPropChanged = false;
        $this->ctorParamNamesCache = [];
        // name → position of every constructor, so a `new` site finds its ctor in O(1)
        // instead of walking the whole function list once per class.
        $this->ctorFnIdx = [];
        $ci = 0;
        foreach ($module->functions as $fn) {
            if (\substr($fn->name, -13) === '____construct') { $this->ctorFnIdx[$fn->name] = $ci; }
            $ci = $ci + 1;
        }
        /** @var array<int, array<string, bool|Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[] = $this->extractCtorPropFacts($fn);
        }
        $this->reduceCtorPropContainers($module, $factsByFn);
        return $this->ctorPropChanged;
    }

    /**
     * Ordered `new` sites of one function, pre-order: `N|S|class` per site, then `N|A|argIndex|class` → the arg's
     * type for each array argument.
     * @return array<string, bool|Type>
     */
    private function extractCtorPropFacts(FunctionDef $fn): array
    {
        $facts = [];
        $skip = !$this->bodyHas($fn, Node::KIND_NEW_OBJ);
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        $this->collectCtorPropSites($fn->body, $facts);
        if ($skip) { $this->checkGateSkip('scanCtorPropContainers', $fn, \count($facts)); }
        return $facts;
    }

    /** @param array<string, bool|Type> $out */
    private function collectCtorPropSites(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_NEW_OBJ) {
            $out[\count($out) . '|S|' . $n->class] = true;
            $i = 0;
            foreach ($n->args as $arg) {
                if ($arg->type->kind === Type::KIND_ARRAY) { $out[\count($out) . '|A|' . (string)$i . '|' . $n->class] = $arg->type; }
                $i = $i + 1;
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectCtorPropSites($c, $out); }
    }

    /**
     * Reads the constructor bodies ({@see ctorStoredParams}) and owns the property writes.
     * @param array<int, array<string, bool|Type>> $factsByFn in module order
     */
    private function reduceCtorPropContainers(Module $module, array $factsByFn): void
    {
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $at) {
                $p1 = \strpos($ek, '|');
                $code = \substr($ek, $p1 + 1, 1);
                $rest = \substr($ek, $p1 + 3);
                $argIdx = 0;
                if ($code === 'A') {
                    $p2 = \strpos($rest, '|');
                    $argIdx = (int)\substr($rest, 0, $p2);
                    $rest = \substr($rest, $p2 + 1);
                }
                $cd = $module->classes[$rest] ?? null;
                if ($cd === null) { continue; }
                // FunctionDef names join class + method with `__`; the ctor
                // method itself is `__construct`, so the mangled name carries
                // four underscores (`Class____construct`).
                $ctorName = $rest . '____construct';
                // Collect ctor parameter names once per constructor. Symfony
                // has many NewObj sites; rescanning the whole function list
                // at every site made this scan O(new-sites × functions).
                $pnames = $this->ctorParamNamesCache[$ctorName] ?? null;
                if ($pnames === null) {
                    $pnames = [];
                    // Searching $module->functions (a typed FunctionDef[] prop)
                    // keeps each $cfn / $param class resolvable under self-host;
                    // a `name → Param[]` map would erase it through the assoc.
                    $cpos = $this->ctorFnIdx[$ctorName] ?? -1;
                    if ($cpos >= 0) {
                        $cfn = $module->functions[$cpos];
                        // Only a param the ctor stores AS IS (`$this->p = $p`,
                        // what promotion lowers to) reveals the property's
                        // type; a same-named param the ctor merely reads gave
                        // HeaderBag::$headers its ctor arg's assoc[string,
                        // string] while set() stored arrays into it, and the
                        // element drop then leaked every inner array.
                        /** @var array<string,bool> $stored */
                        $stored = [];
                        $this->ctorStoredParams($cfn->body, $stored);
                        // The ctor's first param is the implicit `$this`;
                        // call args align with the rest, so drop it.
                        foreach ($cfn->params as $param) {
                            if ($param->name === 'this') { continue; }
                            $pnames[] = isset($stored[$param->name]) ? $param->name : '';
                        }
                    }
                    $this->ctorParamNamesCache[$ctorName] = $pnames;
                }
                if ($code === 'S') {
                    if (\Compile\Stats::$on) {
                        \Compile\Stats::bump('scanCtorProp.new_sites', 1);
                    }
                    continue;
                }
                if ($argIdx >= \count($pnames)) { continue; }
                // Index-match the param name via a counted walk.
                $pname = '';
                $j = 0;
                foreach ($pnames as $cand) {
                    if ($j === $argIdx) { $pname = $cand; }
                    $j = $j + 1;
                }
                if ($pname === '' || !isset($cd->propertyTypes[$pname])) { continue; }
                $cur = $cd->propertyTypes[$pname];
                // Adopt the arg's container type when the property
                // is still unknown, OR upgrade an erased element
                // (vec[unknown]) to the arg's concrete element so
                // the more specific `new Foo($vecOfObj)` call wins
                // over a `new Foo($vecOfUnknown)` regardless of
                // which is visited first.
                $take = $cur->kind === Type::KIND_UNKNOWN;
                if (!$take && $cur->kind === $at->kind) {
                    $curElem = $cur->element;
                    $argElem = $at->element;
                    $curUnk = $curElem === null
                        || $curElem->kind === Type::KIND_UNKNOWN;
                    $argKnown = $argElem !== null
                        && $argElem->kind !== Type::KIND_UNKNOWN;
                    $take = $curUnk && $argKnown;
                }
                if ($take) {
                    if ($this->setPropType($cd, $pname, $at)) { $this->ctorPropChanged = true; }
                }
            }
        }
    }

    /**
     * The names `p` of every `$this->p = $p` in a constructor body.
     * @param array<string,bool> $out
     */
    private function ctorStoredParams(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_STORE_PROPERTY) {
            $sp = $n;
            $obj = $sp->object;
            $val = $sp->value;
            if ($obj->kind === Node::KIND_LOAD_LOCAL && $obj->name === 'this'
                && $val->kind === Node::KIND_LOAD_LOCAL && $val->name === $sp->property) {
                $out[$sp->property] = true;
            }
        }
        foreach (Walk::children($n) as $c) { $this->ctorStoredParams($c, $out); }
    }

    /**
     * Infer `array` PROPERTY element types from getters that return
     * `$this->prop[$idx]` with a concrete declared return type. Sets the
     * ClassDef property to vec[returnType] so element reads / the +1
     * borrow-return retain type correctly.
     */
    private function scanPropElementReturns(Module $module): void
    {
        /** @var array<int, array<string, Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[] = $this->extractPropReturnFacts($fn);
        }
        $this->reducePropElementReturns($module, $factsByFn);
    }

    /**
     * Ordered `return $this->p[$i]` sites of one getter, `N|kind|Class::prop` → its concrete return type
     * (see {@see findPropReturns}). Empty when the function has no usable return type or no `$this`.
     * @return array<string, Type>
     */
    private function extractPropReturnFacts(FunctionDef $fn): array
    {
        $facts = [];
        $rt = $fn->returnType;
        if ($rt === null) { return $facts; }
        $rk = $rt->kind;
        if ($rk === Type::KIND_UNKNOWN || $rk === Type::KIND_VOID
            || $rk === Type::KIND_CELL) { return $facts; }
        // Owning class = the method's `$this` (param 0).
        $cls = '';
        if (\count($fn->params) > 0 && $fn->params[0]->name === 'this'
            && $fn->params[0]->type->kind === Type::KIND_OBJ
            && $fn->params[0]->type->class !== null) {
            $cls = $fn->params[0]->type->class;
        }
        if ($cls === '') { return $facts; }
        $skip = !$this->bodyHas($fn, Node::KIND_RETURN) || !$this->bodyHas($fn, Node::KIND_ARRAY_ACCESS)
            || !$this->bodyHas($fn, Node::KIND_PROPERTY_ACCESS);
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        $this->findPropReturns($fn->body, $cls, $rt, $facts);
        if ($skip) { $this->checkGateSkip('scanPropElementReturns', $fn, \count($facts)); }
        return $facts;
    }

    /**
     * @param array<int, array<string, Type>> $factsByFn in module order
     */
    private function reducePropElementReturns(Module $module, array $factsByFn): void
    {
        /** @var array<string, Type> $found "Class::prop" → element Type */
        $found = [];
        /** @var array<string, string> $keyKind "Class::prop" → the getters' index kind */
        $keyKind = [];
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $rt) {
                $p1 = \strpos($ek, '|');
                $kk = \substr($ek, $p1 + 1, 1);
                $key = \substr($ek, $p1 + 3);
                // Two getters over one property that disagree (`bool
                // visible()` and `array command()` both reading
                // `$this->data[…]`) say its elements are MIXED, not
                // whichever getter came last.
                $prev = $found[$key] ?? null;
                $found[$key] = ($prev === null || $prev->toString() === $rt->toString())
                    ? $rt : Type::cell();
                $pk = $keyKind[$key] ?? $kk;
                $keyKind[$key] = $pk === $kk ? $kk : 'm';
            }
        }
        foreach ($found as $key => $elem) {
            $cut = \strpos($key, '::');
            if ($cut === false || $cut < 0) { continue; }
            $cls = \substr($key, 0, $cut);
            $prop = \substr($key, $cut + 2, \strlen($key) - $cut - 2);
            $cd = $this->classes[$cls] ?? null;
            if ($cd === null) { continue; }
            $cur = $cd->propertyTypes[$prop] ?? null;
            // An UNDECLARED property has no slot to type: it lives in the
            // dynamic bag and reads back as a cell. Typing it from a getter
            // invented a `vec[bool]` slot that the literal stored into it never
            // matched — a SIGSEGV at the read and an empty array at the next.
            if ($cur === null) { continue; }
            if ($cur->kind !== Type::KIND_UNKNOWN
                && !($cur->isVec()
                    && ($cur->element === null || $cur->element->kind === Type::KIND_UNKNOWN))) {
                continue;
            }
            // Keyed the way the getters index it: string keys are an assoc.
            $kk = $keyKind[$key] ?? 'i';
            $this->setPropType($cd, $prop, $kk === 's' ? Type::assoc(Type::string_(), $elem)
                : ($kk === 'm' ? Type::vec(Type::cell()) : Type::vec($elem)));
        }
    }

    /**
     * A PROPERTY a `&` points at from a storing position (`[&$this->n]`) is a
     * CELL for its whole lifetime.
     *
     * The local promotion's twin ({@see \Compile\Mir\Passes\InferNodes::
     * collectRefCellLocals}) and it exists for the identical reason: the holder
     * of the reference reads the slot BY TAG, so a slot that stays `int` hands
     * it a raw word and the value comes back a denormal. The witness this epic
     * is aimed at — symfony's DumpDataCollector — takes references to
     * `private int` and `private bool` properties, which is precisely why
     * "they are already cells" does not apply and the representation has to
     * change.
     *
     * ⚠ The property must be one machine word. A `#[TypeDef]`-narrowed slot
     * cannot hold a cell, so this refuses loudly instead of silently writing a
     * tagged word into a narrower field.
     */
    private function scanRefCellProps(Module $module): void
    {
        /** @var array<int, array<string, bool>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[] = $this->extractRefCellFacts($fn);
        }
        $this->reduceRefCellProps($module, $factsByFn);
    }

    /**
     * What one function says about reference-bound properties: `h:Class::prop` (a `&` of the property, receiver class
     * known), `s:Class::prop` (`$o->p = &$v` with a known receiver), `u:prop` (the same with an untyped receiver: any
     * class declaring the name). Syntactic plus receiver types; no class table is read.
     * @return array<string, bool>
     */
    private function extractRefCellFacts(FunctionDef $fn): array
    {
        $facts = [];
        $skip = !$this->bodyHas($fn, Node::KIND_REF_CELL);
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        $this->findRefCellProps($fn->body, $facts);
        $thisCls = ($fn->params !== [] && $fn->params[0]->name === 'this') ? ($fn->params[0]->type->class ?? '') : '';
        $this->findRefBoundProps($fn->body, $thisCls, $facts);
        if ($skip) { $this->checkGateSkip('scanRefCellProps', $fn, \count($facts)); }
        return $facts;
    }

    /**
     * @param array<int, array<string, bool>> $factsByFn in module order
     */
    private function reduceRefCellProps(Module $module, array $factsByFn): void
    {
        $found = [];
        foreach ($factsByFn as $facts) {
            foreach ($facts as $key => $unused) {
                if (\str_starts_with($key, 'h:')) { $found[\substr($key, 2)] = true; }
            }
        }
        // A property handed by ref to a callee that keeps the reference is the same
        // shape; a narrowed slot there keeps the copy the callee makes (no refusal:
        // the program never wrote a `&` of its own).
        $soft = $module->refStoredProps;
        // `$o->p = &$v` binds the slot itself: it needs the same cell, whatever its declared type.
        foreach ($factsByFn as $facts) {
            foreach ($facts as $key => $unused) {
                if (\str_starts_with($key, 's:')) {
                    $soft[\substr($key, 2)] = true;
                } elseif (\str_starts_with($key, 'u:')) {
                    // This runs before inference: an untyped receiver may be any class declaring the name.
                    $prop = \substr($key, 2);
                    foreach ($module->classes as $cn => $cd) {
                        if (isset($cd->propertyTypes[$prop])) { $soft[$cn . '::' . $prop] = true; }
                    }
                }
            }
        }
        foreach ($soft as $key => $unused) {
            if (isset($found[$key])) { continue; }
            $cut = \strpos($key, '::');
            if ($cut === false || $cut < 0) { continue; }
            $cd = $module->classes[\substr($key, 0, $cut)] ?? null;
            $prop = \substr($key, $cut + 2);
            if ($cd === null || !isset($cd->propertyTypes[$prop]) || $cd->propertyWidth($prop) !== 8) { continue; }
            $found[$key] = true;
        }
        foreach ($found as $key => $unused) {
            $cut = \strpos($key, '::');
            if ($cut === false || $cut < 0) { continue; }
            $cls = \substr($key, 0, $cut);
            $prop = \substr($key, $cut + 2);
            $cd = $module->classes[$cls] ?? null;
            if ($cd === null) { continue; }
            if (!isset($cd->propertyTypes[$prop])) { continue; }
            if ($cd->propertyWidth($prop) !== 8) {
                throw new \RuntimeException(
                    'unsupported: cannot take a storable reference to ' . $cls . '::$' . $prop
                    . ' — the slot is ' . (string)$cd->propertyWidth($prop) . ' bytes and a '
                    . 'reference needs a full word to hold its cell'
                );
            }
            if ($cd->propertyTypes[$prop]->kind !== Type::KIND_CELL) {
                $decl = $cd->propertyMeta[$prop]->declaringClass ?? '';
                $module->refRetypedProps[($decl !== '' ? $decl : $cls) . '::' . $prop] = $cd->propertyTypes[$prop];
            }
            $this->setPropType($cd, $prop, Type::cell());
        }
    }

    /**
     * `Class::prop` keys for every property a {@see \Compile\Mir\RefCell_}
     * points at.
     *
     * ⚠ The child comes from {@see \Compile\Mir\Walk::children}, never from a
     * narrowing helper: this file is a TRAIT, and the `as…(Node): X` idiom does
     * not resolve field offsets there. Three separate symptoms were traced back
     * to that before it was understood — see the note in
     * EmitLlvmLocals::preallocateLocals.
     *
     * @param array<string, bool> $out
     */
    private function findRefCellProps(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_REF_CELL) {
            $kids = Walk::children($n);
            $lv = $kids[0];
            if ($lv->kind === Node::KIND_PROPERTY_ACCESS) {
                $cls = $lv->object->type->class ?? null;
                if ($cls !== null && $cls !== '') { $out['h:' . $cls . '::' . $lv->property] = true; }
            }
            return;
        }
        foreach (Walk::children($n) as $c) { $this->findRefCellProps($c, $out); }
    }

    /**
     * `Class::prop` keys of every `$o->p = &$v`, with the receiver's class known.
     * @param array<string, bool> $out
     */
    private function findRefBoundProps(Node $n, string $thisCls, array &$out): void
    {
        $kids = Walk::children($n);
        if ($n->kind === Node::KIND_STORE_PROPERTY && $kids !== [] && $kids[\count($kids) - 1]->kind === Node::KIND_REF_CELL) {
            $cls = $kids[0]->kind === Node::KIND_LOAD_LOCAL && $kids[0]->name === 'this' && $thisCls !== ''
                ? $thisCls : ($kids[0]->type->class ?? null);
            if ($cls !== null && $cls !== '') {
                $out['s:' . $cls . '::' . $n->property] = true;
            } else {
                $out['u:' . $n->property] = true;
            }
        }
        foreach ($kids as $c) { $this->findRefBoundProps($c, $thisCls, $out); }
    }

    /**
     * A STORABLE reference to an element of an array PROPERTY (`[&$o->a[$k]]`,
     * an `&...$xs` argument) promotes that element into a reference box, so
     * the property's element channel is a cell — the property analogue of
     * {@see InferNodes::collectRefElemBases}. `$r = &$o->a[$k]` is not one: it
     * binds the local to the slot's address in the slot's own representation.
     */
    /**
     * Ordered `N|r|Class::prop` events, one per storable reference into an element of an array property.
     * @param array<string, bool|Type> $out
     */
    private function findRefElemProps(Node $n, bool $byRefRet, array &$out): void
    {
        $src = null;
        if ($n instanceof \Compile\Mir\RefCell_ && $n->refSource->kind === Node::KIND_ARRAY_ACCESS) { $src = $n->refSource; }
        elseif ($n instanceof \Compile\Mir\ArrayAccess_ && $n->refStored) { $src = $n; }
        // `$r = &$o->a[$k]` too: the reference must outlive any growth of the buffer the object can reach
        elseif ($n instanceof \Compile\Mir\RefAddr_ && $n->lvalue->kind === Node::KIND_ARRAY_ACCESS) { $src = $n->lvalue; }
        // `return $this->a[$k]` from a by-ref function hands the caller a reference to the element
        elseif ($byRefRet && $n instanceof \Compile\Mir\Return_ && $n->value !== null && $n->value->kind === Node::KIND_ARRAY_ACCESS) { $src = $n->value; }
        if ($src !== null) {
            $b = $src;
            $guard = 0;
            while ($b instanceof \Compile\Mir\ArrayAccess_ && $guard < 16) { $b = $b->array; $guard = $guard + 1; }
            if ($b instanceof \Compile\Mir\PropertyAccess_) {
                $cls = $b->object->type->class ?? null;
                if ($cls !== null && $cls !== '') { $out[\count($out) . '|r|' . $cls . '::' . $b->property] = true; }
            }
        }
        foreach (Walk::children($n) as $c) { $this->findRefElemProps($c, $byRefRet, $out); }
    }

    private function scanCellElemProps(Module $module): void
    {
        /** @var array<int, array<string, bool|Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[] = $this->extractCellElemFacts($fn, $module->hasRefStoredElems);
        }
        $this->reduceCellElemProps($module, $factsByFn);
    }

    /**
     * Ordered events of one function: the stores of {@see findCellElemStores} (every function, `$this` or not: a
     * static factory's `$o->j = $j` fills slots too; the `$this` arms stay inert with `$cls` empty), then the `r`
     * events of {@see findRefElemProps} (not extern; skipped when the body cannot hold a storable reference).
     * `$refStoredElems` is the module-wide `hasRefStoredElems` input of that skip.
     * @return array<string, bool|Type>
     */
    private function extractCellElemFacts(FunctionDef $fn, bool $refStoredElems): array
    {
        $facts = [];
        $cls = '';
        if (\count($fn->params) > 0 && $fn->params[0]->name === 'this'
            && $fn->params[0]->type->kind === Type::KIND_OBJ
            && $fn->params[0]->type->class !== null) {
            $cls = $fn->params[0]->type->class;
        }
        $skip = !$this->bodyHas($fn, Node::KIND_STORE_PROPERTY) && !$this->bodyHas($fn, 'se:' . Node::KIND_PROPERTY_ACCESS);
        if (!$skip || $this->scanVerifyOn()) {
            $this->findCellElemStores($fn->body, $cls, $facts);
            if ($skip) { $this->checkGateSkip('scanCellElemProps stores', $fn, \count($facts)); }
        }
        if ($fn->isExtern) { return $facts; }
        $skip = !$this->bodyHas($fn, Node::KIND_PROPERTY_ACCESS) || !$this->bodyHas($fn, Node::KIND_ARRAY_ACCESS)
            || (!$refStoredElems && !$fn->returnsByRef && !$this->bodyHas($fn, Node::KIND_REF_CELL) && !$this->bodyHas($fn, Node::KIND_REF_ADDR));
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        $stores = \count($facts);
        $this->findRefElemProps($fn->body, $fn->returnsByRef && !$fn->isGenerator, $facts);
        if ($skip) { $this->checkGateSkip('scanCellElemProps references', $fn, \count($facts) - $stores); }
        return $facts;
    }

    /**
     * @param array<int, array<string, bool|Type>> $factsByFn in module order
     */
    private function reduceCellElemProps(Module $module, array $factsByFn): void
    {
        /** @var array<string, bool|Type> $found "Class::prop" → receives a mixed-value elem store, or the whole
         *  cell-element ARRAY type stored into it */
        $found = [];
        /** @var array<string, string> $cats "Class::prop" → the repr category of its element stores */
        $cats = [];
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $v) {
                $p1 = \strpos($ek, '|');
                $code = \substr($ek, $p1 + 1, 1);
                if ($code === 'r') { continue; }
                $key = \substr($ek, $p1 + 3);
                $cut = \strpos($key, '::');
                if ($cut === false) { continue; }
                $ccls = \substr($key, 0, $cut);
                $cprop = \substr($key, $cut + 2, \strlen($key) - $cut - 2);
                $ccd = $this->classes[$ccls] ?? null;
                if ($code === 'a' || $code === 'b') {
                    // A WHOLE-property store of a CELL into an array-hinted slot. The only
                    // way a cell reaches such a slot is as a boxed array, and the boxing
                    // (boxToCell / a concrete array bound to a `mixed`|`iterable` param)
                    // cellifies the ELEMENTS on the way in. So the slot holds cells even
                    // though the bare `array` hint erased to unknown. A whole-property store of
                    // a CELL-ELEMENT ARRAY is the strongest statement available about what the
                    // slot holds; the stored type is kept whole so the assoc key shape survives.
                    if ($ccd !== null && ($ccd->propertyArrayHinted[$cprop] ?? false)) { $found[$key] = $v; }
                } elseif ($code === 'c') {
                    // A whole-property store whose elements are of ANOTHER representation than
                    // the slot's concrete element: no single raw repr describes both, so the slot
                    // is a cell channel, as for two differing element stores below.
                    $pt = $ccd === null ? null : ($ccd->propertyTypes[$cprop] ?? null);
                    if ($pt !== null && $pt->isArray() && $pt->element !== null
                        && $pt->element->kind !== Type::KIND_CELL && $pt->element->kind !== Type::KIND_UNKNOWN
                        && $this->elemStoreCategory($v) !== $this->elemStoreCategory($pt->element)) {
                        $found[$key] = true;
                    }
                } elseif ($code === 'e') {
                    // A definitely-mixed stored value (a `mixed` param / cell): the slot holds NaN-boxed cells.
                    $found[$key] = true;
                } elseif ($code === 's') {
                    // Element stores of DIFFERENT representations (append included): no single raw repr
                    // can describe the slot, and the runtime repr nibble holds one value. Cells are the
                    // only honest shape.
                    $cat = $this->elemStoreCategory($v);
                    if ($cat !== '') {
                        $prev = $cats[$key] ?? '';
                        if ($prev === '') {
                            $cats[$key] = $cat;
                        } elseif ($prev !== $cat) {
                            $found[$key] = true;
                        }
                    }
                }
            }
        }
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $v) {
                $p1 = \strpos($ek, '|');
                if (\substr($ek, $p1 + 1, 1) !== 'r') { continue; }
                $key = \substr($ek, $p1 + 3);
                if (!isset($found[$key])) { $found[$key] = true; }
            }
        }
        foreach ($module->refElemProps as $key => $unused) {
            $found[$key] ??= true;
        }
        foreach ($found as $key => $seen) {
            $cut = \strpos($key, '::');
            if ($cut === false || $cut < 0) { continue; }
            $cls = \substr($key, 0, $cut);
            $prop = \substr($key, $cut + 2, \strlen($key) - $cut - 2);
            $cd = $this->classes[$cls] ?? null;
            if ($cd === null) { continue; }
            $cur = $cd->propertyTypes[$prop] ?? null;
            if ($cur !== null && !$cur->isArray()) {
                // A whole cell-element ARRAY was stored: that type is exact —
                // keep its key shape rather than flattening to a vec.
                if ($seen instanceof Type && $cur->kind === Type::KIND_UNKNOWN
                    && ($cd->propertyArrayHinted[$prop] ?? false)) {
                    $this->setPropType($cd, $prop, $seen);
                    continue;
                }
                // A bare `array` hint erases to KIND_UNKNOWN, so the slot is not
                // yet an array Type at all — but it IS an array at runtime, and
                // the store above proved its elements are cells. vec[cell] is the
                // honest shape: the unified runtime picks packed vs hashed on the
                // flags word, and inferForeach already tags a cell-element vec's
                // KEY as a cell, so a hashed one still reads its string keys.
                if ($cur->kind !== Type::KIND_UNKNOWN
                    || !($cd->propertyArrayHinted[$prop] ?? false)) { continue; }
                $this->setPropType($cd, $prop, Type::vec(Type::cell()));
                continue;
            }
            if ($cur === null) { continue; }
            if (($cur->element->kind ?? '') === Type::KIND_CELL) { continue; }
            // Preserve the key shape (assoc vs vec); only the element → cell.
            $this->setPropType($cd, $prop, ($cur->key !== null)
                ? Type::assoc($cur->key, Type::cell())
                : Type::vec(Type::cell()));
        }
    }

    /**
     * Type a still-erased array property from a WHOLE-array assignment
     * (`$this->prop = [1, "x"]` / `$this->prop = $typedArray`). A heterogeneous
     * literal types vec[cell]; without lifting that onto the DECLARED property
     * type, a later read (`$this->prop[$i]` / foreach) sees a bare `array` →
     * unknown and returns the raw i64 instead of dispatching on the cell tag (a
     * LOCAL `$a = [1,"x"]` already works — this is the property analogue). A
     * non-array assignment, or two assignments of different array shapes, leaves
     * the property erased.
     */
    private function scanPropTypeFromArrayAssign(Module $module): bool
    {
        /** @var array<int, array<string, bool|Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[] = $this->extractPropArrayAssignFacts($fn);
        }
        return $this->reducePropArrayAssigns($factsByFn);
    }

    /**
     * Ordered whole-property stores through `$this` in one method (`N|Class::prop` → the stored Type, false when
     * it carries no concrete array shape). Empty without a `$this` class.
     * @return array<string, bool|Type>
     */
    private function extractPropArrayAssignFacts(FunctionDef $fn): array
    {
        $facts = [];
        $cls = '';
        if (\count($fn->params) > 0 && $fn->params[0]->name === 'this'
            && $fn->params[0]->type->kind === Type::KIND_OBJ
            && $fn->params[0]->type->class !== null) {
            $cls = $fn->params[0]->type->class;
        }
        if ($cls === '') { return $facts; }
        $skip = !$this->bodyHas($fn, Node::KIND_STORE_PROPERTY);
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        $this->collectPropArrayAssigns($fn->body, $cls, $facts);
        if ($skip) { $this->checkGateSkip('scanPropTypeFromArrayAssign', $fn, \count($facts)); }
        return $facts;
    }

    /**
     * @param array<int, array<string, bool|Type>> $factsByFn in module order
     */
    private function reducePropArrayAssigns(array $factsByFn): bool
    {
        /** @var array<string, Type> */
        $observed = [];   // "Class::prop" → array Type
        $unusable = [];   // "Class::prop" → true
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $vt) {
                $key = \substr($ek, \strpos($ek, '|') + 1);
                if (!($vt instanceof Type)) {
                    $unusable[$key] = true;
                } elseif (!isset($observed[$key])) {
                    $observed[$key] = $vt->withoutShape();
                } elseif (!$this->sameElemShape($observed[$key], $vt)) {
                    $unusable[$key] = true;
                }
            }
        }
        $changed = false;
        foreach ($observed as $key => $at) {
            if (isset($unusable[$key]) || $at === null) { continue; }
            $cut = \strpos($key, '::');
            if ($cut === false || $cut < 0) { continue; }
            $cls = \substr($key, 0, $cut);
            $prop = \substr($key, $cut + 2, \strlen($key) - $cut - 2);
            $cd = $this->classes[$cls] ?? null;
            if ($cd === null) { continue; }
            $cur = $cd->propertyTypes[$prop] ?? null;
            $isErased = $cur === null
                || $cur->kind === Type::KIND_UNKNOWN
                || ($cur->isArray()
                    && ($cur->element === null || $cur->element->kind === Type::KIND_UNKNOWN));
            if (!$isErased) { continue; }
            if ($this->setPropType($cd, $prop, $at)) { $changed = true; }
        }
        return $changed;
    }

    /**
     * Refine a still-erased array property to vec[T] / assoc[K,T] when every
     * `$this->prop[...] = v` stores the SAME concrete scalar/object element.
     * Runs post-inference (values settled), so an element sourced from a
     * now-typed param/foreach is seen concrete. A conflicting shape, or any
     * unknown/cell store, leaves it erased for the other scanners to handle.
     */
    private function scanPropElemFromStores(Module $module): bool
    {
        /** @var array<int, array<string, bool|Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[] = $this->extractPropElemFacts($fn);
        }
        return $this->reducePropElemFromStores($factsByFn);
    }

    /**
     * Ordered store events of one function, see {@see collectPropElemStores}.
     * @return array<string, bool|Type>
     */
    private function extractPropElemFacts(FunctionDef $fn): array
    {
        $facts = [];
        $cls = '';
        if (\count($fn->params) > 0 && $fn->params[0]->name === 'this'
            && $fn->params[0]->type->kind === Type::KIND_OBJ
            && $fn->params[0]->type->class !== null) {
            $cls = $fn->params[0]->type->class;
        }
        // A FREE function / top-level main has no `$this`, but it can still
        // fill another object's property (`$b->xs[] = "a"`) — the collector
        // resolves those from the receiver's type, so scan it too. `$cls`
        // stays '' and only gates the `$this->` arm.
        if (!$this->bodyHas($fn, 'se:' . Node::KIND_PROPERTY_ACCESS)
            && !$this->bodyHas($fn, 'se:' . Node::KIND_ARRAY_ACCESS)) { return $facts; }
        $this->collectPropElemStores($fn->body, $cls, $facts);
        return $facts;
    }

    /**
     * @param array<int, array<string, bool|Type>> $factsByFn in module order
     */
    private function reducePropElemFromStores(array $factsByFn): bool
    {
        /** @var array<string, Type> */
        $observed = [];   // "Class::prop" → element Type (cell when mixed-but-boxable)
        $unusable = [];   // "Class::prop" → true
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $vt) {
                $p1 = \strpos($ek, '|');
                $code = \substr($ek, $p1 + 1, 1);
                $key = \substr($ek, $p1 + 3);
                if ($code === 'U') {
                    $unusable[$key] = true;
                } elseif ($code === 'D') {
                    $this->propElemDynKey[$key] = true;
                } elseif ($code === 'C') {
                    $observed[$key] = Type::cell();
                } elseif ($code === 'R') {
                    foreach ($this->classes as $cn => $cd) {
                        if (\in_array($key, $cd->propertyNames, true)) {
                            $observed[$cn . '::' . $key] = Type::cell();
                        }
                    }
                } elseif (!isset($observed[$key])) {
                    $observed[$key] = $vt;
                } elseif ($observed[$key]->kind !== Type::KIND_CELL
                    && !$this->sameElemShape($observed[$key], $vt)) {
                    $observed[$key] = Type::cell();
                }
            }
        }
        $changed = false;
        foreach ($observed as $key => $elem) {
            if (isset($unusable[$key]) || $elem === null) { continue; }
            $ek = $elem->kind;
            $ok = $ek === Type::KIND_STRING || $ek === Type::KIND_INT
                || $ek === Type::KIND_FLOAT || $ek === Type::KIND_BOOL
                || $ek === Type::KIND_CELL
                || ($ek === Type::KIND_OBJ && $elem->class !== null);
            if (!$ok) { continue; }
            $cut = \strpos($key, '::');
            if ($cut === false || $cut < 0) { continue; }
            $cls = \substr($key, 0, $cut);
            $prop = \substr($key, $cut + 2, \strlen($key) - $cut - 2);
            $cd = $this->classes[$cls] ?? null;
            if ($cd === null) { continue; }
            $cur = $cd->propertyTypes[$prop] ?? null;
            // An element GUESSED from a list-literal default is no claim: a store
            // of another kind (`$o->a[] = 5` into `= ['a']`) widens it to cells.
            if (($cd->propertyElemGuessed[$prop] ?? false) && $cur !== null && $cur->isArray()
                && $cur->element !== null && !$this->sameElemShape($cur->element, $elem)) {
                if ($this->widenPropElemToCell($key)) { $changed = true; }
                continue;
            }
            // Only fill an ERASED slot — never override a concrete or cell element.
            $isErased = $cur === null
                || $cur->kind === Type::KIND_UNKNOWN
                || ($cur->isArray()
                    && ($cur->element === null || $cur->element->kind === Type::KIND_UNKNOWN));
            if (!$isErased) { continue; }
            $keyT = ($cur !== null && $cur->isArray()) ? $cur->key : null;
            if ($keyT === null && isset($this->propElemDynKey[$key])) { $keyT = Type::cell(); }
            if ($this->setPropType($cd, $prop, $keyT !== null ? Type::assoc($keyT, $elem) : Type::vec($elem))) { $changed = true; }
        }
        return $changed;
    }

    /**
     * The STATIC-property analogue of {@see scanPropElemFromStores}. A static's
     * element stores (`B::$xs[] = "a"`) mostly live OUTSIDE the declaring class
     * — top-level or a free function — so the lowering-time AST scan
     * ({@see LowerTypes::inferPropElemFromStores}, which only walks `$this->p`
     * inside `$decl->methods`, and skips statics outright) can never see them.
     * Refine here instead, keyed by the cell symbol every `StaticProp_` carries.
     *
     * Without this a `public static array $xs = []` filled from outside keeps an
     * erased element and the read guesses a repr: `implode` printed string
     * elements as `2.1e-314`, `var_dump` as the raw pointer int.
     */
    private function scanStaticPropElemFromStores(Module $module): bool
    {
        /** @var array<int, array<string, bool|Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[] = $this->extractStaticPropElemFacts($fn);
        }
        return $this->reduceStaticPropElemFromStores($module, $factsByFn);
    }

    /**
     * Ordered store / reference events of one function, see {@see collectStaticPropElemStores}.
     * @return array<string, bool|Type>
     */
    private function extractStaticPropElemFacts(FunctionDef $fn): array
    {
        $facts = [];
        $skip = !$this->bodyHas($fn, Node::KIND_STATIC_PROP)
            || (!$this->bodyHas($fn, 'se:' . Node::KIND_STATIC_PROP)
                && !$this->bodyHas($fn, 'se:' . Node::KIND_ARRAY_ACCESS)
                && !$this->bodyHas($fn, Node::KIND_REF_ADDR) && !$this->bodyHas($fn, Node::KIND_REF_CELL));
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        $this->collectStaticPropElemStores($fn->body, $facts);
        if ($skip) { $this->checkGateSkip('scanStaticPropElemFromStores', $fn, \count($facts)); }
        return $facts;
    }

    /**
     * Folds the events, then owns the default widening and the node-type rewrite walk.
     * @param array<int, array<string, bool|Type>> $factsByFn in module order
     */
    private function reduceStaticPropElemFromStores(Module $module, array $factsByFn): bool
    {
        /** @var array<string, Type> */
        $observed = [];   // global cell symbol → element Type (cell when mixed)
        $unusable = [];   // global cell symbol → true
        /** @var array<string, bool> $refStored global cell symbol → a REF element is stored */
        $refStored = [];
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $vt) {
                $p1 = \strpos($ek, '|');
                $code = \substr($ek, $p1 + 1, 1);
                $key = \substr($ek, $p1 + 3);
                if ($code === 'U') {
                    $unusable[$key] = true;
                } elseif ($code === 'C') {
                    $observed[$key] = Type::cell();
                } elseif ($code === 'R') {
                    $refStored[$key] = true;
                    $observed[$key] = Type::cell();
                } elseif ($code === 'X') {
                    $this->staticElemContra[$key] = true;
                    $refStored[$key] = true;
                    $observed[$key] = Type::cell();
                } elseif (!isset($observed[$key])) {
                    $observed[$key] = $vt;
                } elseif ($observed[$key]->kind !== Type::KIND_CELL
                    && !$this->sameElemShape($observed[$key], $vt)) {
                    $observed[$key] = Type::cell();
                }
            }
        }
        /** @var array<string, Type> $targets */
        $targets = [];
        foreach ($observed as $g => $elem) {
            if (isset($unusable[$g]) && !isset($refStored[$g])) { continue; }
            $ek = $elem->kind;
            $ok = $ek === Type::KIND_STRING || $ek === Type::KIND_INT
                || $ek === Type::KIND_FLOAT || $ek === Type::KIND_BOOL
                || $ek === Type::KIND_CELL
                || ($ek === Type::KIND_OBJ && $elem->class !== null);
            if ($ok) { $targets[$g] = $elem; }
        }
        if ($targets === []) { return false; }
        $changed = false;
        foreach ($this->staticElemContra as $g => $unused) {
            // the declared default was built from the claim: it follows the nodes
            if (isset($targets[$g]) && $this->widenStaticPropElem($module, $g)) { $changed = true; }
        }
        // ONE walk for every retyped slot — a walk per slot was the module
        // times the static properties that have stores.
        $this->rescanTouched = [];
        foreach ($module->functions as $fn) {
            if (!$this->bodyHas($fn, Node::KIND_STATIC_PROP)) { continue; }
            if ($this->retypeStaticPropNodes($fn->body, $targets)) { $changed = true; $this->rescanTouched[$fn->name] = true; }
        }
        if ($changed && $this->ctx !== null) {
            foreach ($targets as $g => $unused) { $this->ctx->changes->addProp($g); }
        }
        return $changed;
    }

    /**
     * Retype every `StaticProp_` reading cell `$g` to vec/assoc of `$elem` —
     * but only where the slot is still ERASED. A default that already fixed a
     * concrete shape (`public static array $xs = [1,2]` → vec[int]) is left
     * alone, exactly as the instance-property scan only fills an erased slot.
     */
    /** @param array<string, Type> $targets global cell symbol → element type */
    private function retypeStaticPropNodes(Node $n, array $targets): bool
    {
        $changed = false;
        if ($n->kind === Node::KIND_STATIC_PROP && isset($targets[$n->global])) {
            $elem = $targets[$n->global];
            $cur = $n->type;
            if ($this->isErasedArrayType($cur)) {
                $keyT = $cur->isArray() ? $cur->key : null;
                $n->type = $keyT !== null ? Type::assoc($keyT, $elem) : Type::vec($elem);
                $changed = true;
            }
            // A docblock that lies: Laravel's `@var array<string, string> $snakeCache`
            // is written `$snakeCache[$k][$j] = v` — what the program STORES says
            // the element is an array, and a scalar element type would index a
            // string. Writes that prove a cell element win over a scalar claim.
            elseif ($elem->kind === Type::KIND_CELL && $cur->isArray() && $cur->element !== null
                && (isset($this->staticElemContra[$n->global]) && $cur->element->kind !== Type::KIND_CELL && $cur->element->kind !== Type::KIND_UNKNOWN
                    || $cur->element->kind === Type::KIND_STRING || $cur->element->kind === Type::KIND_INT
                    || $cur->element->kind === Type::KIND_FLOAT || $cur->element->kind === Type::KIND_BOOL)) {
                $keyT = $cur->key;
                $n->type = $keyT !== null ? Type::assoc($keyT, $elem) : Type::vec($elem);
                $changed = true;
            }
        }
        foreach (Walk::children($n) as $c) {
            if ($this->retypeStaticPropNodes($c, $targets)) { $changed = true; }
        }
        return $changed;
    }

    /**
     * @param array<string, Type> $out
     */
    private function scanAssocPropsNode(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_PROPERTY_ACCESS
                && $se->index->kind !== Node::KIND_NULL_CONST
                && $this->isStringKey($se->index)) {
                $cls = $this->scanObjClass($se->array->object);
                if ($cls !== '') {
                    $out[\count($out) . '|s|' . $cls . '::' . $se->array->property] = $se->value->type;
                }
            }
            // `$this->p[$name][] = $x` / `[$name][$i] = $x`: the string key is the first level's
            $lvl = $se->array;
            while ($lvl->kind === Node::KIND_ARRAY_ACCESS && $lvl->array->kind === Node::KIND_ARRAY_ACCESS) {
                $lvl = $lvl->array;
            }
            if ($lvl->kind === Node::KIND_ARRAY_ACCESS && $lvl->array->kind === Node::KIND_PROPERTY_ACCESS
                && $this->isStringKey($lvl->index)) {
                $cls = $this->scanObjClass($lvl->array->object);
                if ($cls !== '') {
                    $out[\count($out) . '|n|' . $cls . '::' . $lvl->array->property] = Type::unknown();
                }
            }
        }
        foreach (Walk::children($n) as $c) {
            $this->scanAssocPropsNode($c, $out);
        }
    }

    /** Class of an object expression at scan time (`$this` → its obj type). */
    private function scanObjClass(Node $obj): string
    {
        if ($obj->kind === Node::KIND_LOAD_LOCAL) {
            $name = $obj->name;
            if (isset($this->localTypes[$name])) {
                $t = $this->localTypes[$name];
                if ($t->kind === Type::KIND_OBJ && $t->class !== null) {
                    return $t->class;
                }
            }
        }
        return '';
    }

    /**
     * Promote an array/unknown param to `mixed` (cell) when its value is stored
     * into a cell (`mixed`) property — `$this->field = $param`. The store keeps
     * the raw array as-is, so a later cell consumer (var_dump / foreach over the
     * field) mis-reads each raw entry as a tagged cell (a raw int has tag 0 →
     * SIGSEGV). Promoting the param to cell makes the CALL SITE box the
     * argument (its element type is known there, lost once inside the callee) —
     * exactly the path a declared `mixed $param` already takes. Type-directed
     * coercion at the argument boundary; the no-workaround fix for the
     * `array $x` → `mixed` field case.
     */
    private function scanParamCellSinks(FunctionDef $fn): void
    {
        $thisClass = '';
        foreach ($fn->params as $p) {
            if ($p->name === 'this' && $p->type->kind === Type::KIND_OBJ
                && $p->type->class !== null) {
                $thisClass = $p->type->class;
            }
        }
        if ($thisClass === '' || !isset($this->classes[$thisClass])) { return; }
        $cand = [];
        foreach ($fn->params as $idx => $p) {
            if ($p->variadic) { continue; }
            $k = $p->type->kind;
            if ($k === Type::KIND_ARRAY || $k === Type::KIND_UNKNOWN) {
                $cand[$p->name] = $idx;
            }
        }
        if (\count($cand) === 0) { return; }
        $this->cellPropNames = [];
        foreach ($this->classes[$thisClass]->propertyTypes as $pn => $pt) {
            if ($pt->kind === Type::KIND_CELL) { $this->cellPropNames[$pn] = true; }
        }
        if (\count($this->cellPropNames) === 0) { return; }
        $this->cellSinkParams = [];
        $this->collectCellSinkParams($fn->body, $cand);
        foreach ($this->cellSinkParams as $pname => $unused) {
            $idx = $cand[$pname];
            // Fetch the Param to a local before mutating its (mutable) `type` —
            // an indirect write through the readonly `$params` array is rejected
            // (mirrors scanParamElements).
            $param = $fn->params[$idx];
            $param->type = Type::cell();
            $this->localTypes[$pname] = Type::cell();
        }
    }

    private function scanParamElements(FunctionDef $fn): void
    {
        // Candidate params: array-ish with no known element type.
        // Never a closure's: it is invoked through the erased closure ABI, so no
        // call site can ever refute a body-usage guess about its elements.
        if (\str_starts_with($fn->name, '__closure_')) { return; }
        $cand = [];                       // param name → index
        foreach ($fn->params as $idx => $p) {
            if ($p->variadic) { continue; }
            // arrayHinted, not just an erased type: isUnknownArrayElem is also
            // true for KIND_UNKNOWN, which is what an UNTYPED (`mixed`) param
            // erases to — and narrowing one of those to vec[T] is a lie. It is
            // how symfony's `StreamOutput::__construct($stream)` became
            // `array`, so is_resource($stream) folded false and every console
            // app threw "needs a stream as its first argument".
            if (!$p->arrayHinted) { continue; }
            // A guess call sites already refuted is not made again ({@see
            // Param::$elemGuessWithdrawn}) — the retraction has to be monotone.
            if ($p->elemGuessWithdrawn) { continue; }
            if ($this->isUnknownArrayElem($p->type)) { $cand[$p->name] = $idx; }
        }
        if (\count($cand) === 0) { return; }
        // Pass 1: locals bound to `$param[$i]` (the element carriers).
        $this->elemLocalOf = [];
        $this->collectElemLocals($fn->body, $cand);
        // Pass 2: params whose elements are used as strings.
        $this->strParamsFound = [];
        $this->detectStringElemUse($fn->body, $cand);
        // The body's own element writes must agree with the guess: symfony's
        // `AbstractString::wrap` reads `(string)` elements AND stores `new static(…)`
        // and nested arrays back into them, which a vec[string] cannot hold.
        $this->dropRefutedElemGuesses($fn->body);
        foreach ($this->strParamsFound as $pname => $unused) {
            $idx = $cand[$pname];
            // Fetch the Param object to a local before mutating its (mutable)
            // `type` — `$fn->params[$idx]->type = …` is an indirect write
            // through the readonly `$params` array property and is rejected.
            $param = $fn->params[$idx];
            // The KEY stays erased: a bare `array` may arrive keyed by strings or by a
            // mix, and a guess typed `vec` would read a string key as an int.
            $vt = Type::assoc(Type::cell(), Type::string_());
            $param->type = $vt;
            // Mark it a GUESS: read from BODY USAGE, not from a hint, a doc form
            // or a call site. Call sites that later disagree with each other
            // withdraw it ({@see Param::$elemGuessed}, {@see scanCallSiteArrayElems}).
            $param->elemGuessed = true;
            $this->localTypes[$pname] = $vt;
        }
    }

    /** Drop a string-element guess for a param the body stores a non-string element into. */
    private function dropRefutedElemGuesses(Node $n): void
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            $base = $se->array;
            $val = $se->value;
            if ($base->kind === Node::KIND_LOAD_LOCAL && isset($this->strParamsFound[$base->name])) {
                $strCast = false;
                if ($val->kind === Node::KIND_CAST) { $vc = $val; $strCast = $vc->target === 'string'; }
                if (!$strCast && !$this->isStringOperand($val)) { unset($this->strParamsFound[$base->name]); }
            }
        }
        foreach (Walk::children($n) as $c) { $this->dropRefutedElemGuesses($c); }
    }

    /**
     * Refine each non-extern function's bare-`array` param to vec[T] when every
     * call site passes an array arg whose element is the SAME scalar T. Returns
     * true when any param changed (callers re-run inference). Conservative:
     * only scalar elements (string/int/float/bool — no rc), all-agree, and a
     * single observed kind; a disagreement or any non-array/unknown arg drops
     * the candidate.
     */
    /**
     * Lower-cased string literals of the module (a leading `\` dropped): the names a string callable can spell.
     * Memoized per run; {@see run} resets it.
     * @return array<string, true>
     */
    private function dynNameLiterals(Module $module): array
    {
        if ($this->dynNameLits !== null) { return $this->dynNameLits; }
        /** @var array<string, true> $lits */
        $lits = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $skip = !$this->bodyHas($fn, Node::KIND_STRING_CONST);
            if ($skip && !$this->scanVerifyOn()) { continue; }
            $found = 0;
            /** @var Node[] $st */
            $st = [$fn->body];
            while ($st !== []) {
                $n = \array_pop($st);
                if ($n instanceof StringConst) {
                    $lits[\strtolower(\ltrim($n->value, '\\'))] = true;
                    $found = $found + 1;
                    continue;
                }
                foreach (Walk::children($n) as $c) { $st[] = $c; }
            }
            if ($skip) { $this->checkGateSkip('dynNameLiterals', $fn, $found); }
        }
        $this->dynNameLits = $lits;
        return $lits;
    }

    /** @var ?array<string, true> */
    private ?array $dynNameLits = null;
    private function scanCallSiteArrayElems(Module $module): bool
    {
        $this->rescanTouched = [];
        $this->omittedRefSites = [];
        $cand = [];                      // "fn#idx" → true
        $dynCand = [];
        $this->packCand = [];
        $refined = [];                   // "fn#idx" → true (heuristic vec[scalar])
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            // A closure is reached through the erased invoke, never a Call this
            // scan can read — its param has no observable call sites.
            if (\str_starts_with($fn->name, '__closure_')) { continue; }
            // A function a string callable can name (`$f(...$args)`, call_user_func, a factory option) is called with
            // whatever array the callee string meets, through a thunk that conforms its arguments to the parameter
            // types: narrowed to its static callers' shape it throws or crashes on any other. php resolves a
            // string callable by name, so a name spelled as a literal anywhere keeps the declared (erased) params: its
            // candidates stay in the scan but are forced to a conflict below, so a body-usage guess is withdrawn too.
            // A library's own function is called by programs this scan does not see: its call sites here are not all of them.
            $dynNamed = isset($this->dynNameLiterals($module)[\strtolower($fn->name)]) || self::exportedFn($module, $fn);
            $idx = 0;
            foreach ($fn->params as $p) {
                // A prelude BY-REF array param must not be refined here — the
                // same premise violation as scanCallSiteRefParams (see the note
                // there): a prelude fn is emitted linkonce_odr into EVERY module
                // and coalesced to one copy, so this module's call sites are not
                // all of them. Refining made `sort(array &$arr)` compile as
                // vec[string] in one object (rc: __mir_array_alloc + release)
                // and vec[int] in another (arena: __mir_arena_enter) — one
                // symbol, 817 differing lines, two incompatible memory models;
                // whichever the linker kept was wrong for the other caller.
                // Leaving it erased is also what lets Monomorphize see the
                // dimension and clone a `$mono$` copy per concrete caller — the
                // specialization is still wanted, it just needs its own SYMBOL.
                //
                // BY-VALUE params are deliberately still refined: the same ODR
                // hazard exists in principle, but the refinement is load-bearing
                // for correctness today (`array_sum($g[5])` reads raw ints; an
                // erased param would read them as cells → garbage), and fixing
                // that properly means encoding the param types into the prelude
                // SYMBOL, which is a separate change.
                if ($fn->isPrelude && $p->byRef) { $idx = $idx + 1; continue; }
                // Same rule as scanParamElemUse: an UNTYPED param erases to
                // KIND_UNKNOWN, which isUnknownArrayElem also answers true for.
                // Only a param the source actually hinted `array` may be
                // narrowed from its call sites; `mixed` stays mixed.
                //
                // A VARIADIC pack qualifies too, and on the same terms: it IS an
                // array by construction. The caller already built the pack as one
                // array_lit whose type is known (`vec[assoc[cell,cell]]`) while
                // the declared param says `vec[unknown]`; Monomorphize only
                // closes that gap when it actually clones, so a callee it
                // declines to clone (a lone user call site) read every pack
                // element off an untyped buffer. Only the ELEMENT is refined —
                // the pack ABI is one vec param either way.
                if (($p->arrayHinted || $p->variadic) && $this->isUnknownArrayElem($p->type)) {
                    $cand[$fn->name . '#' . (string)$idx] = true;
                    if ($dynNamed) { $dynCand[$fn->name . '#' . (string)$idx] = true; }
                } elseif ($p->variadic && $p->siteRefinedFrom !== null) {
                    // refined in an earlier round: a site whose receiver is erased by now still refutes it
                    $cand[$fn->name . '#' . (string)$idx] = true;
                    $refined[$fn->name . '#' . (string)$idx] = true;
                } elseif (!$p->variadic && $p->type->isArray() && !$p->type->hasShape()
                    && !$p->monoDim) {
                    // A param the per-fn heuristic already refined (e.g. vec[string]
                    // from an ambiguous `$x=$p[$i]; $x[j]` subscript) stays
                    // re-examinable: if call sites CONCRETELY pass a nested array,
                    // that ground truth overrides the guess (see nbody `split`).
                    // A type that carries a SHAPE anywhere (`vec[array{…}]`) is a
                    // docblock claim, not a guess: a site passing the same repr
                    // (`vec[vec[cell]]`) is no new ground truth, and rebuilding
                    // the param from it threw the fields away — the foreach
                    // value was a field-blind `vec[cell]`. The runtime check
                    // guards the claim; TypeCheck refuses a repr that disagrees.
                    $cand[$fn->name . '#' . (string)$idx] = true;
                    if ($dynNamed) { $dynCand[$fn->name . '#' . (string)$idx] = true; }
                    $refined[$fn->name . '#' . (string)$idx] = true;
                }
                if ($p->variadic && isset($cand[$fn->name . '#' . (string)$idx]) && ($cut = \strpos($fn->name, '__', 1)) !== false) {
                    $this->packCand[\strtolower(\substr($fn->name, $cut + 2))][] = $fn->name . '#' . (string)$idx;
                }
                $idx = $idx + 1;
            }
        }
        if (\count($cand) === 0) { return false; }
        $this->callArgCand = $cand;
        /** @var array<int, array<string, Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[$i] = $this->extractCallArgFacts($fn);
        }
        $this->callArgCand = [];
        return $this->reduceCallSiteArrayElems($module, $factsByFn, $cand, $dynCand, $refined);
    }

    /**
     * Ordered call arguments of one function, see {@see callArgElemsAt}.
     * @return array<string, Type>
     */
    private function extractCallArgFacts(FunctionDef $fn): array
    {
        /** @var array<string, Type> $facts */
        $facts = [];
        /** @var array<string, int> $params */
        $params = [];
        $pi = 0;
        foreach ($fn->params as $p) { $params[$p->name] = $pi; $pi = $pi + 1; }
        foreach ($this->bodyNodesOf($fn, 'callsite') as $cn) { $this->callArgElemsAt($cn, $params, $facts); }
        if ($this->scanVerifyOn()) {
            /** @var array<string, Type> $walked */
            $walked = [];
            $this->collectCallArgElems($fn->body, $params, $walked);
            $bad = self::scanTypeMapDiff('facts', $walked, $facts);
            if ($bad !== '') {
                throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: scanCallSiteArrayElems replay differs from the walk in '
                    . $fn->name . ':' . $bad);
            }
        }
        return $facts;
    }

    /**
     * Folds the sites into one observation per candidate (a conflict is sticky and masks every later site, so the order
     * counts), then owns every param write. Reads the callee params live.
     * @param array<int, array<string, Type>> $factsByFn in module order
     * @param array<string, bool> $cand "fn#idx"
     * @param array<string, bool> $dynCand candidates a string callable can name
     * @param array<string, bool> $refined candidates that carry a guess already
     */
    private function reduceCallSiteArrayElems(Module $module, array $factsByFn, array $cand, array $dynCand, array $refined): bool
    {
        /** @var array<string, Type> */
        $observed = [];                  // "fn#idx" → value/element Type
        $conflict = [];                  // "fn#idx" → true
        /** @var array<string, Type> */
        $assocKey = [];                  // "fn#idx" → key Type (assoc-shaped arg)
        $shape = [];                     // "fn#idx" → 'v' (vec) | 'a' (assoc)
        $sawCell = [];                   // "fn#idx" → true (a vec[cell] arg seen)
        $erasedArg = [];                 // "fn#idx" → true (an UNOBSERVABLE arg seen)
        /** @var array<string, string[]> $forward "fn#idx" → caller candidate params its erased sites forward */
        $forward = [];
        $candByFn = self::candPrefixIndex($cand);
        foreach ($factsByFn as $i => $facts) {
            $fname = $module->functions[$i]->name;
            if ($facts === []) { continue; }
            $synth = \Compile\Mir\Passes\TrampolineSynth::isSynthReturn($fname);
            foreach ($facts as $fact => $at) {
                $parts = \explode('|', $fact);
                $code = $parts[1];
                $key = $parts[3];
                $lsbKey = $parts[4];
                if ($code === 'D') {
                    foreach ($this->packCand[$key] ?? [] as $ck) {
                        $conflict[$ck] = true;
                        $erasedArg[$ck] = true;
                        unset($observed[$ck]);
                    }
                    continue;
                }
                // `f(...$xs)`: the pack is no argument of its own — which params its
                // elements reach is a run-time split (keys, length), so the site
                // observes none of them. Read as the argument at this index, the
                // pack's ARRAY type refined the first param to an array of arrays.
                if ($code === 'S') {
                    foreach ([$key, $lsbKey] as $sk) {
                        if ($sk === '') { continue; }
                        $cut = (int)\strrpos($sk, '#') + 1;
                        $from = (int)\substr($sk, $cut);
                        foreach ($candByFn[\substr($sk, 0, $cut)] ?? [] as $ck) {
                            if ((int)\substr($ck, $cut) >= $from) {
                                $conflict[$ck] = true;
                                $erasedArg[$ck] = true;
                                unset($observed[$ck]);
                            }
                        }
                    }
                    continue;
                }
                if ($lsbKey !== '' && isset($cand[$lsbKey])) { $key = $lsbKey; }
                if (!isset($cand[$key]) || isset($conflict[$key])) { continue; }
                // A NULL at a by-ref param is its omitted default (php passes no
                // literal by reference): no argument, nothing to observe. Read as
                // one, it conflicted and masked every later site — a cell-floor
                // `$m` included, so `?array &$m = null` stayed `unknown`.
                if ($code === 'N' && $this->byRefParamKey($key)) { $this->omittedRefSites[$key] = true; continue; }
                // A synthesized dispatcher (an invoke trampoline, a callable arm) hands on an element of its
                // `mixed[]` argument pack: a cell by construction, says nothing about the callee's callers, and is
                // conformed to the parameter at the call ({@see EmitLlvmCalls::trampCellArrayArg}). As a site it
                // floored every array parameter of every method once a module had one dynamic method call, and
                // each direct caller then rebuilt its array as cells per call. A BY-REF parameter still counts:
                // the callee writes the caller's buffer, which a conformed copy would not carry back.
                if ($synth) { continue; }
                // A self-recursive / forwarded arg whose OWN element type is
                // still unknown (a recursive `f($a,...)` passing its own bare
                // `array` param, or a vec[unknown]) carries NO element info — it
                // IS the type being inferred. Skip it instead of conflicting:
                // counting the param's own unresolved state as a conflict would
                // poison a concrete observation from another call site. (Recursive
                // quicksort's `&$a` erased to int → `<` compiled as an integer
                // compare on string pointers; see preserve_known_type_principle.)
                // Only a forwarded CANDIDATE param is deferred — resolved after
                // collection by what that param resolves to. Any other erased
                // arg (a bare-`array` property, a call result) is a site whose
                // elements nobody can see: skipping it let a sibling site's
                // concrete element stand for it.
                if ($this->isUnknownArrayElem($at)) {
                    // An empty `[]` has no element to disagree with.
                    if ($code === 'E') { continue; }
                    $srcKey = $code === 'L' ? $fname . '#' . $parts[2] : '';
                    if ($srcKey !== '' && isset($cand[$srcKey])) {
                        $forward[$key][] = $srcKey;
                        continue;
                    }
                    $conflict[$key] = true;
                    $erasedArg[$key] = true;
                    unset($observed[$key]);
                    continue;
                }
                $isAssoc = $at->isAssoc();
                // A CELL-KEYED array (a mixed int+string key literal, or a
                // buffer rebuilt through a cell-keyed `$o[$k]=…`) reports
                // isAssoc() FALSE — that predicate is string-key-only — AND
                // isVec() true, so it used to be collected as a plain vec and
                // the refinement rebuilt `Type::vec(elem)`, DROPPING the key.
                // The callee's foreach then read a tagged key off the raw i64
                // channel. Carry the key like an assoc does, under its own
                // shape letter so a cell-keyed and a string-keyed site still
                // conflict instead of silently agreeing.
                $isCellKey = !$isAssoc && $at->isArray()
                    && $at->key !== null
                    && $at->key->kind === Type::KIND_CELL;
                // An ASSOC arg refines the param to assoc[K,V] — but ONLY for a
                // NUMERIC value (int/float/bool). A string/cell value stays out:
                // a bare-`array` param that also holds a callable name / mixed is
                // widely used in the compiler's own call machinery, and retyping
                // it assoc there mis-reads the name (a self-host FCC regression).
                if ($isAssoc) {
                    $ve = $at->element;
                    $vk = $ve === null ? '' : $ve->kind;
                    if ($vk !== Type::KIND_INT && $vk !== Type::KIND_FLOAT
                        && $vk !== Type::KIND_BOOL) { $conflict[$key] = true; continue; }
                } elseif (!$at->isVec()) {
                    // A bare CELL argument is an array whose element repr this
                    // site cannot show — and it is NOT evidence for the concrete
                    // refinement another site gave. Record the CELL FLOOR (the
                    // same ground truth a vec[cell] arg records below): the param
                    // resolves to a cell element, this site's body reads tags,
                    // and Monomorphize clones each CONCRETE site off it. Without
                    // the floor the param kept a sibling's `assoc[string,int]`
                    // and this site's boxed values were read as raw ints — the
                    // shape a specialized caller produces when it forwards its
                    // own erased element (`wrap$mono$…(assoc[string,cell])`
                    // calling `build($v)`).
                    //
                    // Natively a docblock element claim is not floored by a bare cell: the call converts the cell's
                    // array to the claimed class at the site ({@see \Compile\Native\LowerCells::cellArg}, a TypeError
                    // when it breaks the claim), so the claim stands for every typed site. Floored, one nullable
                    // array (`array_pop` of a list of arrays is a cell natively) re-typed a whole recursive group of
                    // `array<string, int>` signatures to cell elements, and each typed caller then converted its
                    // buffer at every call (Flow\Forward: 1.4 GB of per-node copies in the native-built compiler).
                    if ($at->kind === Type::KIND_CELL && !$this->nativeClaimStands($key)) { $sawCell[$key] = true; }
                    $conflict[$key] = true; continue;
                }
                // All call sites must agree on the shape (all vec, or all assoc
                // with the same key type).
                $sh = $isAssoc ? 'a' : ($isCellKey ? 'c' : 'v');
                if (isset($shape[$key]) && $shape[$key] !== $sh) {
                    unset($observed[$key]); $conflict[$key] = true; continue;
                }
                if ($isAssoc || $isCellKey) {
                    $kt = $at->key ?? Type::string_();
                    if (isset($assocKey[$key]) && $assocKey[$key]->kind !== $kt->kind) {
                        unset($observed[$key]); $conflict[$key] = true; continue;
                    }
                    $assocKey[$key] = $kt;
                }
                $shape[$key] = $sh;
                $elem = $at->element;
                $ek = $elem === null ? '' : $elem->kind;
                // Scalar elements refine to vec[T]; a CELL element (a
                // heterogeneous literal `[42,"x",3]` → vec[cell], every element
                // box_*'d) refines to vec[cell] so `$a[$i]` reads a tagged cell
                // and the return stays a cell (a consumer dispatches by tag
                // instead of box_int'ing a boxed string back to int(ptr)). The
                // P3 $cell fallback for genuinely-heterogeneous args.
                // A NESTED array element (vec[vec[T]] / vec[assoc]) refines too,
                // so `$b[$i][$j]` carries the inner type instead of erasing to
                // unknown — without this a nested float read is compiled as an
                // integer op on the raw double bits (see nbody).
                // An OBJ element refines too. Without it a bare-`array` param fed
                // an object array kept its element UNKNOWN, so a `mixed` return
                // of a local holding one boxed the raw handle by GUESSING int —
                // `gettype()` said "integer" for both an object and null. The
                // scalar elements already worked precisely BECAUSE they refine
                // here (int → cell via nullBoxesWith, string → `?string`); this
                // puts objects on the same, already-correct path instead of
                // trying to recover the repr at the return boundary.
                $nested = $elem !== null && $elem->isArray();
                $refinable = $ek === Type::KIND_STRING || $ek === Type::KIND_INT
                    || $ek === Type::KIND_FLOAT || $ek === Type::KIND_BOOL
                    || $ek === Type::KIND_CELL || $ek === Type::KIND_OBJ || $nested;
                // NOT a disagreement — an argument whose element cannot be
                // OBSERVED at all (an erased array out of another erased
                // channel). Recorded apart from $conflict because the two
                // want opposite treatment: a caller passing an already-erased
                // array cannot re-encode its elements, so a param one of these
                // reaches must keep whatever repr its callers already speak.
                if (!$refinable) { $conflict[$key] = true; $erasedArg[$key] = true; continue; }
                // A heterogeneous vec[cell] arg (element boxed by nature) records
                // that this param has a CELL floor — even if a differing concrete
                // observation later marks $conflict and unsets $observed. cell is
                // the join of every element repr, so the refiner resolves such a
                // param to vec[cell] (the cell site reads cells; Monomorphize
                // clones each concrete site off it) rather than keeping a body
                // guess that misreads the boxed slots as raw pointers (m8).
                if ($ek === Type::KIND_CELL) { $sawCell[$key] = true; }
                if (!isset($observed[$key])) { $observed[$key] = $elem; }
                elseif (!$this->sameElemShape($observed[$key], $elem)) { unset($observed[$key]); $conflict[$key] = true; }
            }
        }
        foreach ($dynCand as $dk => $_) {
            $conflict[$dk] = true;
            unset($observed[$dk]);
        }
        // A site that forwards its caller's still-erased candidate param says
        // what that param will say: nothing, if it resolves to no observation or
        // a conflict. Then the site is an erased one — `array_map` fed an
        // erased `?array` param was refined to vec[string] off a sibling call
        // and read that site's closures as strings.
        $fwdChanged = true;
        while ($fwdChanged) {
            $fwdChanged = false;
            foreach ($forward as $fk => $srcs) {
                if (isset($conflict[$fk])) { continue; }
                foreach ($srcs as $sk) {
                    if (isset($conflict[$sk]) || !isset($observed[$sk])) {
                        $conflict[$fk] = true;
                        $erasedArg[$fk] = true;
                        unset($observed[$fk]);
                        $fwdChanged = true;
                        break;
                    }
                }
            }
        }
        // An LSB copy (`Owner__m__lsbScope`) is reached through the same dispatcher as its
        // original, never by name, so no call site ever observes it. It must still end up
        // speaking the original's parameter ABI: the dispatcher hands every arm the one argument
        // list, and a copy left at its declared `vec[obj]` read the original's `vec[cell]` as raw
        // object pointers.
        foreach ($module->functions as $cfn) {
            $lp = \strpos($cfn->name, '__lsb');
            if ($lp === false || $lp === 0) { continue; }
            $baseName = \substr($cfn->name, 0, $lp);
            $ci = 0;
            foreach ($cfn->params as $cp) {
                $bk = $baseName . '#' . (string)$ci;
                $ck = $cfn->name . '#' . (string)$ci;
                $ci = $ci + 1;
                if (!isset($cand[$bk]) || !isset($cand[$ck])) { continue; }
                if (isset($observed[$bk])) { $observed[$ck] = $observed[$bk]; }
                if (isset($conflict[$bk])) { $conflict[$ck] = true; }
                if (isset($assocKey[$bk])) { $assocKey[$ck] = $assocKey[$bk]; }
                if (isset($shape[$bk])) { $shape[$ck] = $shape[$bk]; }
                if (isset($sawCell[$bk])) { $sawCell[$ck] = true; }
                if (isset($erasedArg[$bk])) { $erasedArg[$ck] = true; }
            }
        }
        $changed = false;
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $idx = 0;
            foreach ($fn->params as $p) {
                $key = $fn->name . '#' . (string)$idx;
                $idx = $idx + 1;
                if (!isset($cand[$key])) { continue; }
                // A heterogeneous vec[cell] site cannot be specialized per-repr,
                // so cell is the param's floor: resolve to vec[cell] even when a
                // differing concrete site marked $conflict (which unset $observed
                // and would otherwise leave a wrong body guess in place). The
                // cell site then reads cells directly and Monomorphize clones
                // each CONCRETE site off this erased-cell param (m8). Idempotent:
                // skip when the param already carries a cell element.
                //
                // A PRELUDE callee fed an ERASED arg (one whose elements nobody can
                // see: an untyped fused-closure result, a bare-`array` property) has
                // the same floor. Its body is linkonce_odr, so no module may guess
                // an element repr for it; the guess it started from (vec[string])
                // read an int buffer's raw words as string pointers.
                if (isset($sawCell[$key]) || ($fn->isPrelude && isset($erasedArg[$key]))) {
                    $cur = $p->type;
                    $already = $cur->isArray() && $cur->element !== null
                        && $cur->element->kind === Type::KIND_CELL;
                    // A BY-REF param is every caller's own buffer, and a method or a
                    // static call gets no clone: its concrete callers' arrays follow
                    // the param to cell elements ({@see retypeByRefParamElems}), or
                    // the body read and wrote a `vec[vec[int]]` caller's raw buffer
                    // as cells (#773).
                    if ($p->byRef) { $this->byRefElemRetyped[$key] = true; }
                    if (!$already) {
                        $p->type = isset($assocKey[$key])
                            ? Type::assoc($assocKey[$key], Type::cell())
                            : Type::vec(Type::cell());
                        $this->rescanTouched[$fn->name] = true;
                        $changed = true;
                    }
                    continue;
                }
                // Call sites that disagree WITH EACH OTHER withdraw a body-usage
                // GUESS. The guess is now known wrong for at least one caller,
                // and leaving it standing is a hard stop rather than a missed
                // optimisation: TypeCheck's arrayReprConflict refuses the
                // program. symfony/dependency-injection's PhpDumper reads its
                // elements as strings (`(string) $argument`) while two call
                // sites hand it `[$definition]`, and that single parameter
                // stopped the whole tier-3 build.
                //
                // WITHDRAWN to a CELL element (the key kept): `vec[cell]` /
                // `assoc[K, cell]`, the shape an erased array's elements already
                // have at run time, so a caller passing an erased array (#318)
                // needs no re-encode, and a cell element is not `concrete()`, so
                // the conflict check has nothing left to refuse. The guess is
                // flagged withdrawn (`elemGuessWithdrawn`) so it is not re-made.
                //
                // Never a PRELUDE function — its body is emitted linkonce_odr
                // into every module, so this module's call sites are not all of
                // them (the premise that already keeps this scan off prelude
                // by-ref params).
                if (isset($conflict[$key])) {
                    if (!$fn->isPrelude && $p->elemGuessed) {
                        $cur = $p->type;
                        $k = isset($assocKey[$key]) ? $assocKey[$key]
                            : ($cur->isArray() ? $cur->key : null);
                        $p->type = $k !== null
                            ? Type::assoc($k, Type::cell())
                            : Type::vec(Type::cell());
                        $p->elemGuessed = false;
                        $p->elemGuessWithdrawn = true;
                        if ($p->byRef) { $this->byRefElemRetyped[$key] = true; }
                        $this->rescanTouched[$fn->name] = true;
                        $changed = true;
                    } elseif ($p->siteRefinedFrom !== null && !$p->siteRefineWithdrawn) {
                        // Refuted by a site that was erased when the refinement
                        // was made. Back to the declared erased type — which is
                        // also what a prelude body started from, so no module's
                        // copy of it is specialized from this one's sites.
                        $p->type = $p->siteRefinedFrom;
                        $p->siteRefineWithdrawn = true;
                        $this->rescanTouched[$fn->name] = true;
                        $changed = true;
                    }
                    continue;
                }
                if (!isset($observed[$key])) {
                    // Every site omits this by-ref `?array &$p = null`: nothing to
                    // refine from: the declared array rides a cell slot, which
                    // also holds the default null.
                    if (isset($this->omittedRefSites[$key])) { $changed = $this->byRefArrayFloor($fn, $idx - 1) || $changed; }
                    continue;
                }
                // An already-refined param is only overridden by a NESTED-array
                // or a CELL observation — never fight a legitimate vec[string]
                // whose call sites pass scalar-element arrays. A call site that
                // concretely passes a heterogeneous vec[cell] is ground truth:
                // the runtime slots hold NaN-boxed cells, so a body-usage guess
                // of vec[string] (raw ptr slots) reads the boxed cell as a raw
                // string ptr → SIGSEGV (`f(array $a){ strlen($a[0]); }` fed a
                // `["x",1,2.5]`). Retype to vec[cell] so the read unboxes.
                $param = $fn->params[$idx - 1];
                // The KEY is the other way round: sites that now hand a param refined to a vec (in an early round,
                // off a site's `@return T[]` still trusted as packed) string or cell keys are ground truth over the
                // guess. It moves to the cell key channel, which reads either kind, keeping its element; kept packed,
                // its foreach read each string key as an int (symfony `ResolveInstanceofConditionalsPass::
                // mergeConditionals(array $instanceofConditionals)`, fed a getter NarrowReturns re-keys late).
                if (isset($refined[$key]) && isset($assocKey[$key]) && !$param->siteRefineWithdrawn
                    && self::keyShapeOf($param->type) === 'v') {
                    $param->type = Type::assoc(Type::cell(), $param->type->element ?? $observed[$key]);
                    $this->rescanTouched[$fn->name] = true;
                    $changed = true;
                    continue;
                }
                if (isset($refined[$key]) && !$observed[$key]->isArray()
                    && $observed[$key]->kind !== Type::KIND_CELL) { continue; }
                if ($param->siteRefineWithdrawn) { continue; }
                $newT = isset($assocKey[$key])
                    ? Type::assoc($assocKey[$key], $observed[$key])
                    : Type::vec($observed[$key]);
                // A site observation refines the ELEMENT of an already-typed
                // param, never its KEY shape: a site seen as a vec while its
                // string keys were still untyped (an early inference round)
                // turned a doc-typed `array<string, bool[]>` into
                // `vec[vec[cell]]`, and as a declared type it had no
                // `siteRefinedFrom` to withdraw to when the later rounds saw the
                // assoc — every reader then walked the string keys as ints.
                if (isset($refined[$key]) && $param->type->isArray()
                    && self::keyShapeOf($param->type) !== self::keyShapeOf($newT)) { continue; }
                // A parameter already refined to exactly this in an earlier run is
                // not a change: marking it one re-inferred it and every caller,
                // transitively, in every InferTypes run for nothing.
                if ($param->type->exactString() === $newT->exactString()) { continue; }
                if (!isset($refined[$key]) && $param->siteRefinedFrom === null) {
                    $param->siteRefinedFrom = $param->type;
                }
                $param->type = $newT;
                $this->rescanTouched[$fn->name] = true;
                $changed = true;
            }
        }
        // A closure's by-ref `array &$p`: no site this scan reads (invokes, spreads, callbacks), so the declared
        // array rides a cell slot; its known invokes widen their locals ({@see refCellArgAt}).
        foreach ($module->functions as $fn) {
            if ($fn->isPrelude || !\str_starts_with($fn->name, '__closure_')) { continue; }
            foreach ($fn->params as $i => $p) {
                if ($p->byRef && $p->arrayHinted && !$p->variadic) { $changed = $this->byRefArrayFloor($fn, $i) || $changed; }
            }
        }
        return $changed;
    }

    /**
     * A by-ref array param inference left `unknown` (an erased `array &$p` nothing refines) → a cell: the
     * slot an untyped `&$p` has, which holds the caller's array, the `?array` null and a spread's REF box
     * alike; its callers' slots widen to it ({@see refArgSlotSink}).
     */
    private function byRefArrayFloor(FunctionDef $fn, int $idx): bool
    {
        $p = $fn->params[$idx];
        if (!$p->byRef || $p->type->kind !== Type::KIND_UNKNOWN) { return false; }
        $p->type = Type::cell();
        $this->rescanTouched[$fn->name] = true;
        return true;
    }

    /**
     * Move a doc-declared `T[]` / `array<V>` param to the TAGGED KEY CHANNEL
     * when a call site hands it a string-keyed (or already cell-keyed) array.
     * Returns true when any param changed (callers re-run inference).
     *
     * `T[]` commits the ELEMENT and says nothing about the keys — php has no
     * packed-vs-hashed distinction in a type expression, and `array<K, V>` is
     * the spelling that commits a key type. Lowering it to a packed vec is a
     * good default and a bad certainty: symfony/var-dumper's ServerDumper
     * declares `@param ContextProviderInterface[] $contextProviders Context
     * providers INDEXED BY CONTEXT NAME` and is handed exactly that, which used
     * to be a hard compile error (the key-repr check in {@see TypeCheck} was
     * right that the two disagreed — the assumption it checked against was the
     * defect).
     *
     * The promotion is `assoc[cell, T]`: only the KEY moves to the tagged
     * channel — `emitForeach` already picks `__mir_array_key_cell_at` for a cell
     * key, and an index store dispatches through `set_cell` — while the ELEMENT
     * type survives untouched, so nothing about the value channel changes. Over
     * a genuinely packed argument the same reader returns `box_int(i)`, which is
     * the right answer there too.
     *
     * Deliberately narrow:
     *  - only a param the DOC form marked ({@see Param::$docList}) — an inferred
     *    vec is the compiler's own conclusion from real stores and stays packed;
     *  - never a variadic (its 0..n keys are the compiler's own construction);
     *  - never a by-ref param, whose caller slot keeps the original repr;
     *  - never an EXTERN (its type is fixed by the `.sig`) and never a PRELUDE
     *    function, which is emitted linkonce_odr into every module: this
     *    module's call sites are not all of them, and two modules promoting
     *    differently would coalesce to one symbol with two key channels — the
     *    same ODR premise that keeps {@see scanCallSiteArrayElems} off them.
     */
    private function scanDocListKeyPromote(Module $module): bool
    {
        $this->rescanTouched = [];
        $this->rescanProps = [];
        $cand = [];                      // "fn#idx" → true
        // A native library's caller is a program nobody has seen: its keys are the program's.
        /** @var array<string, bool> $open */
        $open = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern || $fn->isPrelude) { continue; }
            $exported = \Compile\Native\NativeLib::$building && isset(\Compile\Native\NativeLib::$bodies[$fn->name]);
            $idx = 0;
            foreach ($fn->params as $p) {
                $i = $idx;
                $idx = $idx + 1;
                if (!$p->docList || $p->byRef || $p->variadic) { continue; }
                if (!$p->type->isArray()) { continue; }
                // Idempotent: a param already on the tagged key channel (this
                // scan's own output, or a cell-keyed refinement from elsewhere)
                // is done.
                $k = $p->type->key;
                if ($k !== null && $k->kind === Type::KIND_CELL) { continue; }
                $cand[$fn->name . '#' . (string)$i] = true;
                if ($exported) { $open['a|' . $fn->name . '#' . (string)$i] = true; }
            }
        }
        // The same question for a PROPERTY declared `@var T[]`: the slot the
        // parameter is handed on to. Without it the promotion stops at the
        // parameter and trades a clean compile error for a WRONG ANSWER — the
        // witness prints its key as a raw pointer — which is the worse of the
        // two by a distance.
        $propCand = [];                  // "Class::prop" → true
        foreach ($this->classes as $cname => $cd) {
            foreach ($cd->propertyDocList as $prop => $isDoc) {
                if (!$isDoc) { continue; }
                $pt = $cd->propertyTypes[$prop] ?? null;
                if ($pt === null || !$pt->isArray()) { continue; }
                $pk = $pt->key;
                if ($pk !== null && $pk->kind === Type::KIND_CELL) { continue; }
                // Already off the packed channel: {@see scanAssocProps} keyed it
                // by string from its own stores. Re-keying it by cell here while
                // that scan (which reads a cell-keyed array as a vec) keys it back at
                // the end of every run was a two-rescan ping-pong per run.
                if ($pt->isAssoc()) { continue; }
                $propCand[$cname . '::' . $prop] = true;
            }
        }
        if (\count($cand) === 0 && \count($propCand) === 0) { return false; }
        /** @var array<int, array<string, bool>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[] = $this->extractDocListKeyFacts($fn);
        }
        if ($this->scanVerifyOn()) {
            $walked = [];
            foreach ($module->functions as $fn) {
                $this->collectDocListKeyArgs($fn->body, $walked);
            }
            $replayed = [];
            foreach ($factsByFn as $facts) {
                foreach ($facts as $ek => $unused) { $replayed[$ek] = true; }
            }
            $bad = self::scanSetDiff('promote', $walked, $replayed);
            if ($bad !== '') {
                throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: scanDocListKeyPromote replay differs from the walk:' . $bad);
            }
        }
        $factsByFn[] = $open;
        return $this->reduceDocListKeyPromote($module, $factsByFn, $cand, $propCand);
    }

    /**
     * `a|fn#idx` / `p|Class::prop` → a site in this function hands that slot a non-packed array.
     * @return array<string, bool>
     */
    private function extractDocListKeyFacts(FunctionDef $fn): array
    {
        $facts = [];
        foreach ($this->bodyNodesOf($fn, 'callsite') as $cn) {
            $this->docListKeyArgsAt($cn, $facts);
        }
        return $facts;
    }

    /**
     * @param array<int, array<string, bool>> $factsByFn in module order
     * @param array<string, bool> $cand "fn#idx"
     * @param array<string, bool> $propCand "Class::prop"
     */
    private function reduceDocListKeyPromote(Module $module, array $factsByFn, array $cand, array $propCand): bool
    {
        $promote = [];                   // "fn#idx" / "Class::prop" → true
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $unused) {
                $key = \substr($ek, 2);
                if (\substr($ek, 0, 1) === 'a') {
                    if (isset($cand[$key])) { $promote[$key] = true; }
                } elseif (isset($propCand[$key])) {
                    $promote[$key] = true;
                }
            }
        }
        if (\count($promote) === 0) { return false; }
        $changed = false;
        foreach ($module->functions as $fn) {
            if ($fn->isExtern || $fn->isPrelude) { continue; }
            $idx = 0;
            foreach ($fn->params as $p) {
                $key = $fn->name . '#' . (string)$idx;
                $idx = $idx + 1;
                if (!isset($promote[$key])) { continue; }
                $param = $fn->params[$idx - 1];
                $elem = $param->type->element;
                $newT = Type::assoc(Type::cell(), $elem === null ? Type::unknown() : $elem);
                if ($param->type->exactString() === $newT->exactString()) { continue; }
                $param->type = $newT;
                $this->rescanTouched[$fn->name] = true;
                $changed = true;
            }
        }
        foreach ($this->classes as $cname => $cd) {
            foreach ($cd->propertyDocList as $prop => $isDoc) {
                if (!isset($promote[$cname . '::' . $prop])) { continue; }
                $pt = $cd->propertyTypes[$prop] ?? null;
                if ($pt === null) { continue; }
                $elem = $pt->element;
                if ($this->setPropType($cd, $prop, Type::assoc(
                    Type::cell(),
                    $elem === null ? Type::unknown() : $elem,
                ))) { $this->rescanProps[$prop] = true; $changed = true; }
            }
        }
        return $changed;
    }

    /**
     * Record every candidate param a call site hands a non-int-keyed array.
     *
     * The call flavors are the ones {@see collectCallArgElems} resolves, plus
     * `new C(...)` — a constructor is a call site like any other, and leaving it
     * out is how a ctor parameter stayed erased long enough to lose its
     * ownership (see ctor-array-param-store-borrows).
     *
     * @param array<string,bool> $out
     */
    private function collectDocListKeyArgs(Node $n, array &$out): void
    {
        $this->docListKeyArgsAt($n, $out);
        foreach (Walk::children($n) as $c) {
            $this->collectDocListKeyArgs($c, $out);
        }
    }

    /**
     * The per-node step of {@see collectDocListKeyArgs}; replayed over
     * {@see bodyNodesOf} like {@see callArgElemsAt}.
     * @param array<string,bool> $out
     */
    private function docListKeyArgsAt(Node $n, array &$out): void
    {
        // `$this->prop = <string-keyed array>` — the property analogue of an
        // argument, and the step that carries the promotion past the parameter.
        if ($n->kind === Node::KIND_STORE_PROPERTY) {
            $sp = $n;
            $cls = $sp->object->type->class ?? '';
            if ($cls !== '' && $this->keyIsNonPacked($sp->value->type)) {
                $out['p|' . $cls . '::' . $sp->property] = true;
            }
        }
        $fnName = '';
        $args = null;
        $base = 0;
        if ($n->kind === Node::KIND_CALL) {
            $fnName = $n->function;
            $args = $n->args;
        } elseif ($n->kind === Node::KIND_METHOD_CALL) {
            $mc = $n;
            $cls = $mc->object->type->class ?? '';
            if ($cls !== '') { $fnName = $cls . '__' . $mc->method; $args = $mc->args; $base = 1; }
        } elseif ($n->kind === Node::KIND_STATIC_CALL) {
            $sc = $n;
            if ($sc->class !== '') { $fnName = $sc->class . '__' . $sc->method; $args = $sc->args; }
        } elseif ($n->kind === Node::KIND_NEW_OBJ) {
            $no = $n;
            if ($no->class !== '') { $fnName = $no->class . '____construct'; $args = $no->args; $base = 1; }
        }
        if ($args !== null) {
            /** @var \Compile\Mir\Node[] $argl */
            $argl = $args;
            $i = 0;
            foreach ($argl as $a) {
                if ($this->keyIsNonPacked($a->type)) { $out['a|' . $fnName . '#' . (string)($base + $i)] = true; }
                $i = $i + 1;
            }
        }
    }

    /**
     * Does this array type prove the packed int-key reader is the wrong one?
     *
     * An UNKNOWN (never inferred) arg is erased too. A STRING key is the witness; a CELL key is one already — both say the raw
     * i64 key channel cannot read it. An erased array (a cell: `array` out of a
     * function the docblock never narrowed) is one too: its keys are the
     * program's, and a `mixed[]` doc is no promise they are packed. Anything else
     * (int-keyed, a typed array without a string / cell key) leaves the slot
     * packed.
     */
    private function keyIsNonPacked(Type $t): bool
    {
        if ($t->kind === Type::KIND_CELL || $t->kind === Type::KIND_UNKNOWN) { return true; }
        if (!$t->isArray()) { return false; }
        $k = $t->key;
        if ($k === null) { return false; }
        return $k->kind === Type::KIND_STRING || $k->kind === Type::KIND_CELL;
    }

    /** Names a body assigns WHOLE (a `StoreLocal`), closures excluded — a
     *  by-ref capture inside one is a different word. @param array<string,bool> $out */
    private function collectWholeStores(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_STORE_LOCAL) { $out[$n->name] = true; }
        if ($n->kind === Node::KIND_CLOSURE) { return; }
        foreach (Walk::children($n) as $c) {
            $this->collectWholeStores($c, $out);
        }
    }

    /** A function a library exports: neither a class's, a `$mono$` clone nor a closure (those keep this module's call sites). */
    private static function exportedFn(Module $module, FunctionDef $fn): bool
    {
        return $module->isLibraryModule && !\str_contains($fn->name, '$') && (!\str_contains($fn->name, '__') || (\Compile\Native\PrebuiltStdlib::$building && isset(\Compile\Native\NativeLib::$bodies[$fn->name]))) && \Manticore\Sig::isExported($module, $fn);
    }

    /**
     * Refine an UNTYPED by-ref param (`&$p` with no type hint → cell) to the
     * concrete type every call site passes. Only pointer-carrying types
     * (string / array / object) are refined — those misread as a NaN-boxed
     * cell; int/float/bool by-ref already work through the raw i64 slot. A
     * conflicting or unobserved site leaves the param a cell.
     */
    private function scanCallSiteRefParams(Module $module): bool
    {
        $cand = [];                      // "fn#idx" → true
        foreach ($module->functions as $fn) {
            if (self::exportedFn($module, $fn)) { continue; }
            foreach ($this->extractRefParamCands($fn) as $ck => $unusedC) { $cand[$ck] = true; }
        }
        if (\count($cand) === 0) { return false; }
        /** @var array<string, bool> $candCallees */
        $candCallees = [];
        foreach ($cand as $ck => $unused) {
            $cut = \strrpos($ck, '#');
            if ($cut !== false) { $candCallees['callf:' . \substr($ck, 0, $cut)] = true; }
        }
        /** @var array<int, array<string, bool|Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            // only a skip: a body calling no candidate has no fact the reduce would keep
            if (!$this->bodyHasAnyOf($fn, $candCallees)) { continue; }
            $factsByFn[] = $this->extractRefArgFacts($fn);
        }
        return $this->reduceCallSiteRefParams($module, $cand, $factsByFn);
    }

    /**
     * The `fn#idx` by-ref params of one function that call sites may refine.
     * @return array<string, bool>
     */
    private function extractRefParamCands(FunctionDef $fn): array
    {
        $cand = [];
        if ($fn->isExtern) { return $cand; }
        // A prelude function is emitted linkonce_odr into EVERY module that
        // uses it, and the linker keeps one copy — so this module's call
        // sites are not all of them, and the body it compiles may be the one
        // another object ends up running. Narrowing on the sites visible here
        // makes two objects define the same symbol with different bodies
        // (e.g. sort() over vec[int] takes the arena path while sort() over
        // vec[string] takes __mir_array_alloc + rc release), and whichever
        // the linker keeps is wrong for the other caller. The scan's whole
        // premise — that an unobserved site leaves the param a cell — only
        // holds for a symbol this module owns outright.
        if ($fn->isPrelude) { return $cand; }
        // A body that ASSIGNS the by-ref param whole (`$v = (int)$v`,
        // `$v = [$v]`) owns its representation: the caller's word may come
        // back as any kind, so the call sites' type is no contract to
        // narrow to — the param stays a cell and the callers' slots follow
        // it ({@see scanRefCellArgWiden}). An element or property store
        // through the param leaves the word itself alone and narrows fine.
        $anyRef = false;
        foreach ($fn->params as $p) {
            if ($p->byRef && !$p->variadic
                && ($p->type->kind === Type::KIND_CELL
                    || $p->type->kind === Type::KIND_UNKNOWN)) { $anyRef = true; }
        }
        if (!$anyRef) { return $cand; }
        $whole = [];
        $this->collectWholeStores($fn->body, $whole);
        $idx = 0;
        foreach ($fn->params as $p) {
            if ($p->byRef && !$p->variadic
                && ($p->type->kind === Type::KIND_CELL
                    || $p->type->kind === Type::KIND_UNKNOWN)
                && !isset($whole[$p->name])) {
                $cand[$fn->name . '#' . (string)$idx] = true;
            }
            $idx = $idx + 1;
        }
        return $cand;
    }

    /**
     * Ordered call arguments of one function, see {@see collectRefArgTypes}.
     * @return array<string, bool|Type>
     */
    private function extractRefArgFacts(FunctionDef $fn): array
    {
        $facts = [];
        $this->collectRefArgTypes($fn->body, $facts);
        return $facts;
    }

    /**
     * @param array<string, bool> $cand
     * @param array<int, array<string, bool|Type>> $factsByFn in module order
     */
    private function reduceCallSiteRefParams(Module $module, array $cand, array $factsByFn): bool
    {
        /** @var array<string, Type> */
        $observed = [];                  // "fn#idx" → Type
        $conflict = [];                  // "fn#idx" → true
        foreach ($factsByFn as $facts) {
            foreach ($facts as $ek => $at) {
                $p1 = \strpos($ek, '|');
                $code = \substr($ek, $p1 + 1, 1);
                $rest = \substr($ek, $p1 + 3);
                $p2 = \strpos($rest, '|');
                $i = (int)\substr($rest, 0, $p2);
                $callee = \substr($rest, $p2 + 1);
                if ($code === 'S') {
                    $pre = $callee . '#';
                    foreach ($cand as $ck => $_) {
                        if (\str_starts_with($ck, $pre) && (int)\substr($ck, \strlen($pre)) >= $i) {
                            unset($observed[$ck]);
                            $conflict[$ck] = true;
                        }
                    }
                    continue;
                }
                $key = $callee . '#' . (string)$i;
                if (!isset($cand[$key]) || isset($conflict[$key])) { continue; }
                if (!isset($observed[$key])) { $observed[$key] = $at; }
                elseif (!$this->sameElemShape($observed[$key], $at)) {
                    unset($observed[$key]);
                    $conflict[$key] = true;
                }
            }
        }
        $changed = false;
        foreach ($module->functions as $fn) {
            if ($fn->isExtern) { continue; }
            $idx = 0;
            foreach ($fn->params as $p) {
                $key = $fn->name . '#' . (string)$idx;
                $idx = $idx + 1;
                if (!isset($cand[$key])) { continue; }
                if (isset($conflict[$key]) || !isset($observed[$key])) { continue; }
                $t = $observed[$key];
                if ($t->kind === Type::KIND_STRING || $t->isArray()
                    || $t->kind === Type::KIND_OBJ) {
                    // Read the Param handle into a local BEFORE mutating it: a
                    // nested write `$fn->params[$i]->type = …` is rejected by Zend
                    // as an indirect modification of the readonly `$params` array
                    // (a plain read + index is fine). The self-built compiler does
                    // not enforce readonly, so this fired only under the Zend cold
                    // seed — and only once a stdlib fn first triggered a refinement
                    // (a recursive `array &$p` observed concrete). Param is shared
                    // by handle, so this still updates the entry in place.
                    $param = $fn->params[$idx - 1];
                    $param->type = $t;
                    $changed = true;
                }
            }
        }
        return $changed;
    }

    /**
     * Unify each `global $g` variable's type across ALL scopes. A global-backed
     * StaticLocalDecl_ is hard-lowered `int` ({@see LowerFromAst::lowerGlobal}),
     * so a function that only reads the global — `global $g; return $g;` with no
     * local store — keeps the int type and renders a string global as a raw
     * pointer int (and skips rc). Join the value type of every store into the
     * global (across every function + `__main`) and seed the map; the decl reads
     * it so pure-read scopes carry the real type. Returns true if any global
     * gained a non-int type (→ re-infer).
     */
    /**
     * Type each uninitialised `static $x;` from the stores it receives.
     *
     * `static $x;` lowers hard to `int` (there is no initialiser to type it
     * from), and unlike an ordinary local its value SURVIVES the call — so the
     * read at the top of the next call is not flow-reachable from the store
     * that filled it and keeps the int. symfony's ConsoleOutput is exactly
     * this: `static $stdout; if ($stdout) return $stdout; return $stdout =
     * \STDOUT;` handed the second caller the resource POINTER as an int, and
     * StreamOutput's is_resource() check threw.
     *
     * The join is per FUNCTION, keyed by the decl's cell (already unique per
     * function+var). Same shape as {@see scanGlobalTypes}; a global-backed decl
     * is skipped, that scan owns it.
     */
    private function scanStaticLocalTypes(Module $module): bool
    {
        /** @var array<int, array<string, bool|Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[$i] = $this->extractStaticLocalFacts($fn);
        }
        return $this->reduceStaticLocalTypes($module, $factsByFn);
    }

    /**
     * Ordered slot requests of one function, keyed `N|code|cell`: `D` null link-time default, `C` the slot is a
     * cell, `X` the slot takes this array type (compared whole), `K` the slot takes this type (compared by kind).
     * @return array<string, bool|Type>
     */
    private function extractStaticLocalFacts(FunctionDef $fn): array
    {
        $facts = [];
        /** @var array<string,bool> $active */
        $active = [];
        /** @var array<string,string> $cells */
        $cells = [];
        if (!$this->bodyHas($fn, Node::KIND_STATIC_LOCAL_DECL)) { return $facts; }
        /** @var array<string,Type> $initTypes */
        $initTypes = [];
        $this->collectPlainStaticLocals($fn->body, $active, $cells, $initTypes);
        if (\count($active) === 0) { return $facts; }
        /** @var array<string,Type> $observed */
        $observed = [];
        /** @var array<string,Type> $elems */
        $elems = [];
        $elemBad = [];
        $strKey = [];
        /** @var array<string,Type> $elemAll */
        $elemAll = [];
        /** @var array<string,string> $aliasOf */
        $aliasOf = [];
        $this->collectGlobalStoreTypes($fn->body, $active, $observed, $elems, $elemBad, $strKey, $elemAll, $aliasOf);
        /** @var array<string,array<string,bool>> $kinds */
        $kinds = [];
        $this->collectStaticStoreKinds($fn->body, $active, $kinds);
        // A static a stored reference points at (`$l10n[$d] = &$noop`) is a
        // ref-cell target: its readers see through the reference and expect
        // a cell there, so the module slot — initialiser included — is one.
        if ($this->bodyHas($fn, Node::KIND_REF_CELL)) {
            /** @var array<string, bool> $refSrc */
            $refSrc = [];
            $this->collectRefCellLocals($fn->body, $refSrc);
            foreach ($refSrc as $rname => $unusedR) {
                $rcell = $cells[$rname] ?? '';
                if ($rcell === '') { continue; }
                // A null start rides the 0 word only in a pointer slot; a cell's null is boxed.
                $rit = $initTypes[$rname] ?? null;
                if ($rit === null || $rit->kind === Type::KIND_NULL) { $facts[\count($facts) . '|D|' . $rcell] = true; }
                $facts[\count($facts) . '|C|' . $rcell] = true;
            }
        }
        // A by-ref foreach binds `$v` to an element: the name reads in the
        // ELEMENT's representation from then on, and, the textual binding
        // being flow-insensitive, before the loop too. The slot agrees.
        /** @var array<string, Type> $boundTypes */
        $boundTypes = [];
        \Compile\Mir\LocalSlots::boundRefTypes($fn->body, $boundTypes);
        foreach ($boundTypes as $bname => $bt) {
            $bcell = $cells[$bname] ?? '';
            if ($bcell === '') { continue; }
            $bit = $initTypes[$bname] ?? null;
            if ($bit !== null && $bit->kind === $bt->kind) { continue; }
            if ($bit === null || $bit->kind === Type::KIND_NULL) { $facts[\count($facts) . '|D|' . $bcell] = true; }
            $facts[\count($facts) . '|C|' . $bcell] = true;
        }
        // A static a closure captures by reference is one word shared with
        // the closure's capture param, which the capture-site type does not pin
        // (`use (&$s)` over `static $s = 5` while the body stores a string):
        // the slot is a cell, the initialiser boxed into it.
        if ($this->bodyHas($fn, Node::KIND_CLOSURE)) {
            /** @var array<string, bool> $capSrc */
            $capSrc = [];
            $this->collectRefCapturedNames($fn->body, $active, $capSrc);
            foreach ($capSrc as $cname => $unusedC) {
                $ccell = $cells[$cname] ?? '';
                if ($ccell === '') { continue; }
                $cit = $initTypes[$cname] ?? null;
                if ($cit === null || $cit->kind === Type::KIND_NULL) { $facts[\count($facts) . '|D|' . $ccell] = true; }
                $facts[\count($facts) . '|C|' . $ccell] = true;
            }
        }
        // An array static whose element stores disagree with the element
        // its initialiser gave it (`static $seen = ['k' => 'v']; $seen['n']
        // = 1;`) holds both kinds: its element is a cell, as for a global.
        foreach ($cells as $name => $cell) {
            $ot = $observed[$name] ?? ($initTypes[$name] ?? null);
            if ($ot === null) { continue; }
            $oe = $ot->isArray() ? $ot->element : null;
            if ($cell === '' || $oe === null
                || $oe->kind === Type::KIND_CELL || $oe->kind === Type::KIND_UNKNOWN) { continue; }
            $mixed = false;
            foreach ($elemAll as $ek => $et) {
                if (!\str_starts_with($ek, $name . '#')) { continue; }
                if (!$this->sameElemShape($oe, $et)) { $mixed = true; break; }
            }
            if (!$mixed) { continue; }
            $wt = $ot->isAssoc()
                ? Type::assoc($ot->key ?? Type::string_(), Type::cell())
                : Type::vec(Type::cell());
            $facts[\count($facts) . '|X|' . $cell] = $wt;
        }
        // An array static initialised erased (`static $data = [];`) and filled by element stores takes the
        // element those stores join to (an array element included): the `[]` alone says nothing, and an erased
        // element held no REF cell for `array_pop($data[$h])`.
        foreach ($cells as $name => $cell) {
            $it = $initTypes[$name] ?? null;
            // (so does `static $cache;` with no initialiser that only element stores fill: `$cache[$k] ??= new C()`)
            $bare = $it === null && !isset($kinds[$name]);
            if ($cell === '' || (!$bare && ($it === null || !$it->isArray() || !$this->isErasedArrayType($it))) || isset($observed[$name])) { continue; }
            /** @var array{0: ?Type, 1: bool, 2: bool, 3: bool} $acc element join, string key seen, unusable store seen, `[]` stored */
            $acc = [null, false, false, false];
            $this->collectStaticElemStores($fn->body, $name, $acc);
            $ej = $acc[0];
            if ($ej === null && !$acc[2] && !$acc[3]) { continue; }
            if ($acc[3] && ($ej === null || $ej->isArray())) {
                // an empty literal is an array of whatever the elements stores put in it: the other arrays' shape, or cells
                $ej = $ej ?? Type::vec(Type::cell());
            } elseif ($acc[3]) {
                $ej = Type::cell();
            }
            $ej = $acc[2] || $ej === null ? Type::cell() : $ej;
            $wt = $acc[1] ? Type::assoc(Type::string_(), $ej) : Type::vec($ej);
            $facts[\count($facts) . '|X|' . $cell] = $wt;
        }
        foreach ($kinds as $name => $ks) {
            if (isset($ks[Type::KIND_UNKNOWN])) { continue; }
            // An INITIALISED static (`static $s = '';`) is typed by its
            // initialiser, and that is the whole answer only while every
            // store agrees with it. A store of another kind (`$s = $c ===
            // false ? '' : $c`, a cell) needs the slot to be ONE
            // representation for both: a cell, the initialiser boxed into
            // it ({@see EmitLlvmObjects::emitStaticLocalDecl}). Left alone
            // the slot was read as a raw string and held a NaN-boxed one.
            if (isset($initTypes[$name])) {
                $ks[$initTypes[$name]->kind] = true;
                if (\count($ks) < 2) { continue; }
                $cell = $cells[$name] ?? '';
                if ($cell === '') { continue; }
                $facts[\count($facts) . '|C|' . $cell] = true;
                continue;
            }
            $cell = $cells[$name] ?? '';
            if ($cell === '') { continue; }
            $t = $observed[$name] ?? Type::unknown();
            // The slot starts NULL and that null is observable (`static $f;
            // if ($f === null) { $f = 1.5; }`). ONE pointer kind carries it
            // as the 0 word; a SCALAR kind cannot (int 0 IS 0, so `=== null`
            // folded to false and the init branch never ran), and neither
            // can a slot two kinds share. Such a slot is a CELL: NaN-boxed
            // null at link time, every store boxes
            // ({@see inferFunctionOnce} pins it via refCellLocalsCur).
            $ptrOnly = \count($ks) === 1 && !isset($ks[Type::KIND_INT])
                && !isset($ks[Type::KIND_FLOAT]) && !isset($ks[Type::KIND_BOOL])
                && !isset($ks[Type::KIND_CELL]) && !isset($ks[Type::KIND_NULL]);
            if (!$ptrOnly) {
                $t = Type::cell();
                $facts[\count($facts) . '|D|' . $cell] = true;
            }
            if ($t->kind === Type::KIND_UNKNOWN) { continue; }
            $facts[\count($facts) . '|K|' . $cell] = $t;
        }
        return $facts;
    }

    /**
     * @param array<int, array<string, bool|Type>> $factsByFn in module order
     */
    private function reduceStaticLocalTypes(Module $module, array $factsByFn): bool
    {
        $changed = false;
        foreach ($factsByFn as $i => $facts) {
            $fnName = $module->functions[$i]->name;
            foreach ($facts as $ek => $t) {
                $p1 = \strpos($ek, '|');
                $code = \substr($ek, $p1 + 1, 1);
                $cell = \substr($ek, $p1 + 3);
                if ($code === 'D') {
                    $this->setGlobalCellDefault($module, $cell, new IntConst(\Compile\MemoryAbi::CELL_NULL, Type::int_()));
                    continue;
                }
                $prev = $this->staticLocalTypes[$cell] ?? null;
                if ($code === 'C') {
                    if ($prev !== null && $prev->kind === Type::KIND_CELL) { continue; }
                    $this->staticLocalTypes[$cell] = Type::cell();
                } else {
                    if ($prev !== null && ($code === 'X' ? $prev->exactString() === $t->exactString() : $prev->kind === $t->kind)) { continue; }
                    $this->staticLocalTypes[$cell] = $t;
                }
                $this->rescanTargets[$fnName] = true;
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * Element stores `$name[k] = v` / `$name[] = v` in `$n`, for {@see scanStaticLocalTypes}: `$acc[0]` the joined
     * element (a cell once two disagree), `$acc[1]` a string key seen, `$acc[2]` a store no static shape takes (an
     * untyped value, a computed key). A copy of one of its own elements (`$name[$a] = $name[$b]`) adds nothing.
     * `$acc[3]` an empty `[]` stored (no element evidence of its own).
     * @param array{0: ?Type, 1: bool, 2: bool, 3: bool} $acc
     */
    private function collectStaticElemStores(Node $n, string $name, array &$acc): void
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT && $n->array->kind === Node::KIND_LOAD_LOCAL && $n->array->name === $name) {
            $v = $n->value;
            $root = $v;
            while ($root->kind === Node::KIND_ARRAY_ACCESS) { $root = $root->array; }
            $self = $v->kind === Node::KIND_ARRAY_ACCESS && $root->kind === Node::KIND_LOAD_LOCAL && $root->name === $name;
            if (!$self) {
                $vt = $v->type;
                $idx = $n->index;
                if ($idx->kind !== Node::KIND_NULL_CONST) {
                    if ($this->isStringKey($idx)) { $acc[1] = true; } elseif ($idx->type->kind !== Type::KIND_INT) { $acc[2] = true; }
                }
                if ($v instanceof \Compile\Mir\ArrayLit && $v->elements === []) {
                    $acc[3] = true;
                } elseif ($vt->kind === Type::KIND_UNKNOWN || $vt->kind === Type::KIND_VOID || $vt->kind === Type::KIND_NULL
                    || ($vt->isArray() && $this->isErasedArrayType($vt))) {
                    $acc[2] = true;
                } elseif ($acc[0] === null) {
                    $acc[0] = $vt;
                } elseif ($acc[0]->kind !== Type::KIND_CELL && !$this->sameElemShape($acc[0], $vt)) {
                    $acc[0] = Type::cell();
                }
            }
        }
        foreach (Walk::children($n) as $ch) { $this->collectStaticElemStores($ch, $name, $acc); }
    }

    /** Uninitialised, non-global-backed static locals: name → true, name → cell.
     *  @param array<string,bool>   $active
     *  @param array<string,string> $cells */
    /** The value KINDS every real (non-self) store hands an active static local.
     *  @param array<string,bool> $active @param array<string,array<string,bool>> $kinds */
    private function collectStaticStoreKinds(Node $n, array $active, array &$kinds): void
    {
        if ($n->kind === Node::KIND_STORE_LOCAL) {
            $s = $n;
            $selfStore = $s->value->kind === Node::KIND_LOAD_LOCAL && $s->value->name === $s->name;
            if (isset($active[$s->name]) && !$selfStore) {
                $kinds[$s->name][$s->value->type->kind] = true;
            }
        }
        foreach (Walk::children($n) as $ch) { $this->collectStaticStoreKinds($ch, $active, $kinds); }
    }

    /** Replace a module global cell's link-time initialiser. */
    private function setGlobalCellDefault(Module $module, string $cell, Node $default): void
    {
        $gi = 0;
        foreach ($module->globalNames as $g) {
            if ($g === $cell) { $module->globalDefaults[$gi] = $default; return; }
            $gi = $gi + 1;
        }
    }

    /**
     * @param array<string,Type> $initTypes name → its initialiser's type
     * @param array<string,bool> $active
     * @param array<string,string> $cells
     */
    private function collectPlainStaticLocals(Node $n, array &$active, array &$cells, array &$initTypes): void
    {
        if ($n->kind === Node::KIND_STATIC_LOCAL_DECL) {
            $d = $n;
            if (!\str_starts_with($d->cell, '@g_')) {
                $active[$d->name] = true;
                $cells[$d->name] = $d->cell;
                if ($d->init !== null) { $initTypes[$d->name] = $d->init->type; }
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectPlainStaticLocals($c, $active, $cells, $initTypes); }
    }

    /**
     * The names of $active a closure literal in this body captures by reference.
     * @param array<string,bool> $active
     * @param array<string,bool> $out
     */
    private function collectRefCapturedNames(Node $n, array $active, array &$out): void
    {
        if ($n->kind === Node::KIND_CLOSURE) {
            $i = -1;
            foreach ($n->captures as $c) {
                $i = $i + 1;
                if (!($n->captureByRef[$i] ?? false) || $c->kind !== Node::KIND_LOAD_LOCAL) { continue; }
                if (isset($active[$c->name])) { $out[$c->name] = true; }
            }
        }
        foreach (Walk::children($n) as $ch) { $this->collectRefCapturedNames($ch, $active, $out); }
    }

    private static function isSuperglobalVar(string $n): bool
    {
        return $n === '_SERVER' || $n === '_ENV' || $n === '_GET' || $n === '_POST'
            || $n === '_COOKIE' || $n === '_FILES' || $n === '_REQUEST' || $n === '_SESSION';
    }

    /**
     * Globals `__main` assigns before it runs anything that could read them:
     * the leading run of top-level statements made of constants, array
     * literals, operators and stores. Anything else ends the run.
     * ponytail: the first call, echo or `if` ends the run, whatever it does; a global first assigned after it is
     * treated as readable before its store (a cell). Judge the callee by its global reads if that costs a hot global.
     * @return array<string, bool>
     */
    private function globalsAssignedFirst(Module $module): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        foreach ($module->functions as $fn) {
            if ($fn->name !== '__main') { continue; }
            foreach (Walk::children($fn->body) as $st) {
                if (!$this->runsNoUserCode($st)) { break; }
                if ($st->kind === Node::KIND_STORE_LOCAL && $st->value->kind !== Node::KIND_NULL_CONST) { $out[$st->name] = true; }
            }
        }
        return $out;
    }

    private function runsNoUserCode(Node $n): bool
    {
        $k = $n->kind;
        if ($k !== Node::KIND_STORE_LOCAL && $k !== Node::KIND_STATIC_LOCAL_DECL && $k !== Node::KIND_BLOCK
            && $k !== Node::KIND_INT_CONST && $k !== Node::KIND_FLOAT_CONST && $k !== Node::KIND_STRING_CONST
            && $k !== Node::KIND_BOOL_CONST && $k !== Node::KIND_NULL_CONST && $k !== Node::KIND_ARRAY_LIT
            && $k !== Node::KIND_ADD && $k !== Node::KIND_SUB && $k !== Node::KIND_MUL && $k !== Node::KIND_NEG
            && $k !== Node::KIND_CONCAT) {
            return false;
        }
        foreach (Walk::children($n) as $c) {
            if (!$this->runsNoUserCode($c)) { return false; }
        }
        return true;
    }

    private function scanGlobalTypes(Module $module): bool
    {
        if (\count($module->globalVarNames) === 0) { return false; }
        /** @var array<int, array<string, bool|Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[$i] = $this->extractGlobalFacts($fn);
        }
        return $this->reduceGlobalTypes($module, $factsByFn);
    }

    /**
     * What one function says about module globals: `G|name` (a global-backed static decl binds `name`), then the
     * ordered events `N|A|target|source` (a reference alias), `N|L|name` (a store, value = the stored Type; a
     * self-store or an unknown value is left out), `N|P|name` (`$GLOBALS['name'] = v`), `N|B|name` (a by-ref foreach binds `name`, value = the element Type), `N|E|k|name` (an element
     * store, value = its Type; k = `a` append or int key, `s` string key, `b` key that fits neither) and
     * `N|C|name` (a name a closure captures by reference). Which of these names are global HERE is the reduce's
     * call (`__main` binds every `global` name without a decl), so a function without decls yields nothing
     * unless it is `__main`.
     * @return array<string, bool|Type>
     */
    private function extractGlobalFacts(FunctionDef $fn): array
    {
        $facts = [];
        $active = [];
        $isMain = $fn->name === '__main';
        $skip = !$this->bodyHas($fn, Node::KIND_STATIC_LOCAL_DECL);
        if ($skip && !$isMain && !$this->scanVerifyOn()) { return $facts; }
        $this->collectGlobalBacked($fn->body, $active);
        if ($skip) { $this->checkGateSkip('scanGlobalTypes', $fn, \count($active)); }
        foreach ($active as $name => $unusedA) { $facts['G|' . $name] = true; }
        if (!$isMain && \count($active) === 0) { return $facts; }
        $this->collectGlobalEvents($fn->body, $facts);
        /** @var array<string, Type> $boundTypes */
        $boundTypes = [];
        \Compile\Mir\LocalSlots::boundRefTypes($fn->body, $boundTypes);
        foreach ($boundTypes as $bname => $bt) {
            if ($bt->kind !== Type::KIND_UNKNOWN) { $facts[\count($facts) . '|B|' . $bname] = $bt; }
        }
        if (!$isMain && $this->bodyHas($fn, Node::KIND_CLOSURE)) { $this->collectRefCapturedEvents($fn->body, $facts); }
        return $facts;
    }

    /** @param array<string, bool|Type> $out */
    private function collectGlobalEvents(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_REF_ALIAS) {
            $out[\count($out) . '|A|' . $n->target . '|' . $n->source] = true;
        } elseif ($n->kind === Node::KIND_STORE_LOCAL) {
            $s = $n;
            // A self-store (`$x = $x`) is a merge shadow planMergeShadow planted, not a definition.
            $selfStore = $s->value->kind === Node::KIND_LOAD_LOCAL && $s->value->name === $s->name;
            if (!$selfStore) {
                // A store NODE typed cell over a concrete value BOXES it: the slot receives a cell.
                $t = $s->type->kind === Type::KIND_CELL ? Type::cell() : $s->value->type;
                if ($t->kind !== Type::KIND_UNKNOWN) { $out[\count($out) . '|L|' . $s->name] = $t; }
            }
        } elseif ($n->kind === Node::KIND_STORE_STATIC_PROP && \str_starts_with($n->global, '@g_')) {
            $vt = $n->value->type;
            if ($vt->kind !== Type::KIND_UNKNOWN) { $out[\count($out) . '|P|' . \substr($n->global, 3)] = $vt; }
        } elseif ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_LOAD_LOCAL) {
                $k = 'a';
                if ($se->index->kind !== Node::KIND_NULL_CONST) {
                    if ($this->isStringKey($se->index)) {
                        $k = 's';
                    } elseif ($se->index->type->kind !== Type::KIND_INT) {
                        $k = 'b';
                    }
                }
                $out[\count($out) . '|E|' . $k . '|' . $se->array->name] = $se->value->type;
            }
        }
        foreach (Walk::children($n) as $ch) { $this->collectGlobalEvents($ch, $out); }
    }

    /** @param array<string, bool|Type> $out */
    private function collectRefCapturedEvents(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_CLOSURE) {
            $i = -1;
            foreach ($n->captures as $c) {
                $i = $i + 1;
                if (!($n->captureByRef[$i] ?? false) || $c->kind !== Node::KIND_LOAD_LOCAL) { continue; }
                $out[\count($out) . '|C|' . $c->name] = true;
            }
        }
        foreach (Walk::children($n) as $ch) { $this->collectRefCapturedEvents($ch, $out); }
    }

    /**
     * @param array<int, array<string, bool|Type>> $factsByFn in module order
     */
    private function reduceGlobalTypes(Module $module, array $factsByFn): bool
    {
        foreach ($module->globalVarNames as $gname) { $this->mainGlobalNames[$gname] = true; }
        /** @var array<string, Type> */
        $observed = [];                  // var name → joined Type
        /** @var array<string, Type> */
        $elems = [];                     // var name → stored element Type
        $elemBad = [];                   // var name → element unusable
        $strKey = [];                    // var name → seen a string-keyed store
        /** @var array<string, Type> */
        $elemAll = [];                   // "name#kind" → an element store's Type
        /** @var array<string, bool> $refCaptured */
        $refCaptured = [];
        foreach ($factsByFn as $i => $facts) {
            $fname = $module->functions[$i]->name;
            $active = [];                // names that are global-backed HERE
            foreach ($facts as $ek => $unusedF) {
                if (\str_starts_with($ek, 'G|')) { $active[\substr($ek, 2)] = true; }
            }
            // `__main` binds every `global $x` name to the same `@g_x` cell
            // without a StaticLocalDecl_ ({@see EmitLlvmModule::emitFunction}),
            // so the decl walk finds nothing there and the top-level `$g = []`
            // that establishes the global's shape was invisible to this scan.
            if ($fname === '__main') {
                foreach ($module->globalVarNames as $gname) { $active[$gname] = true; }
            }
            if (\count($active) === 0) { continue; }
            /** @var array<string,string> $aliasOf */
            $aliasOf = [];
            foreach ($facts as $ek => $v) {
                if (\str_starts_with($ek, 'G|')) { continue; }
                $parts = \explode('|', $ek);
                $code = $parts[1];
                if ($code === 'A') {
                    $src = $aliasOf[$parts[3]] ?? $parts[3];
                    if (isset($active[$src])) { $aliasOf[$parts[2]] = $src; }
                } elseif ($code === 'L') {
                    $gname = $aliasOf[$parts[2]] ?? $parts[2];
                    if (isset($active[$gname])) {
                        $observed[$gname] = isset($observed[$gname])
                            ? $this->unionTypes($observed[$gname], $v)
                            : $v;
                    }
                } elseif ($code === 'P') {
                    // `$GLOBALS['x'] = v` stores straight into the module cell, so a
                    // `global $x` elsewhere must type from it.
                    $gname = $parts[2];
                    if (isset($this->mainGlobalNames[$gname])) {
                        $observed[$gname] = isset($observed[$gname]) ? $this->unionTypes($observed[$gname], $v) : $v;
                    }
                } elseif ($code === 'E') {
                    $name = $parts[3];
                    if (!isset($active[$name])) { continue; }
                    if ($v->kind !== Type::KIND_UNKNOWN) { $elemAll[$name . '#' . $v->kind] = $v; }
                    // The KEY decides vec-vs-assoc; a key that fits neither is the generic dynamic case.
                    if ($parts[2] === 's') {
                        $strKey[$name] = true;
                    } elseif ($parts[2] === 'b') {
                        $elemBad[$name] = true;
                    }
                    if (!$this->isBoxablePropElem($v)) {
                        $elemBad[$name] = true;
                    } elseif (!isset($elems[$name])) {
                        $elems[$name] = $v;
                    } elseif ($elems[$name]->kind !== Type::KIND_CELL
                        && !$this->sameElemShape($elems[$name], $v)) {
                        $elems[$name] = Type::cell();
                    }
                } elseif ($code === 'B') {
                    // A by-ref foreach binding a global reads it in the element's representation: that joins in as a store.
                    $bname = $parts[2];
                    if (isset($active[$bname])) {
                        $observed[$bname] = isset($observed[$bname]) ? $this->unionTypes($observed[$bname], $v) : $v;
                    }
                }
            }
            // A `global $x` a closure inside a FUNCTION captures by reference: the capture
            // param shares the module cell, and the stores `__main` makes are invisible to
            // this frame's own disagreement test ({@see scanByRefCaptureWiden}). The cell
            // is a CELL for every scope. `__main`'s own captures keep that test.
            foreach ($facts as $ek => $unusedC) {
                $parts = \explode('|', $ek);
                if (\count($parts) === 3 && $parts[1] === 'C' && isset($active[$parts[2]])) { $refCaptured[$parts[2]] = true; }
            }
        }
        $changed = false;
        foreach ($refCaptured as $rname => $unusedR) { $observed[$rname] = Type::unknown(); unset($elems[$rname]); }
        // A global reached ONLY by appends (`$g = []` types the empty literal
        // unknown, so the join above records nothing) still has its element
        // evidence in $elems — walk both maps, not just $observed.
        $names = [];
        foreach ($observed as $name => $t) { $names[$name] = true; }
        foreach ($elems as $name => $t) { $names[$name] = true; }
        foreach ($elemBad as $name => $t) { $names[$name] = true; }
        // A superglobal is ONE slot shared by every module of the program — a
        // library `.o` declares it, the application defines it — so its
        // representation cannot be any one module's join of its own stores
        // (the same rule as a `linkonce_odr` body: never specialise a shared
        // symbol from module-local information). It is always a CELL, the
        // self-describing representation every module agrees on. A user
        // `global $x` cell is a strong per-module definition: a second module
        // naming it is a duplicate-symbol link error, so it is never shared.
        foreach ($module->globalVarNames as $gname) {
            if (!self::isSuperglobalVar($gname)) { continue; }
            $observed[$gname] = Type::unknown();
            unset($elems[$gname]);
            $names[$gname] = true;
        }
        // A read that may precede every assignment answers NULL, which an int /
        // float / bool word (natively an array word too) cannot hold: such a
        // global is a cell starting NULL. Strings and objects are a null pointer.
        $assigned = $this->globalsAssignedFirst($module);
        foreach ($module->globalVarNames as $gname) {
            if (!isset($assigned[$gname]) && !self::isSuperglobalVar($gname)) { $names[$gname] = true; }
        }
        foreach ($names as $name => $_) {
            $t = $observed[$name] ?? null;
            if (!isset($assigned[$name]) && !self::isSuperglobalVar($name)
                && ($t === null || $t->isArray() || $t->kind === Type::KIND_INT
                    || $t->kind === Type::KIND_FLOAT || $t->kind === Type::KIND_BOOL)) {
                $t = Type::unknown();
                unset($elems[$name], $elemBad[$name]);
            }
            // An array global whose element is still erased takes the element
            // joined from its appends — the `$g[] = v` shape carries the only
            // evidence of what the global holds. An append also PROVES the
            // global is an array, so a still-shapeless global qualifies too.
            $erasedArray = $t === null || $this->isErasedArrayType($t);
            if ($erasedArray && isset($elems[$name]) && !isset($elemBad[$name])) {
                $keyT = isset($strKey[$name])
                    ? Type::string_()
                    : (($t !== null && $t->isArray()) ? $t->key : null);
                $newT = $keyT !== null
                    ? Type::assoc($keyT, $elems[$name])
                    : Type::vec($elems[$name]);
                $prevT = $this->globalVarTypes[$name] ?? null;
                if ($prevT === null || $prevT->exactString() !== $newT->exactString()) {
                    $this->globalVarTypes[$name] = $newT;
                    $changed = true;
                }
                continue;
            }
            // An element store whose key or value fits no static shape (a
            // computed key, a stored reference: WordPress's
            // `$l10n[$domain] = &$noop_translations`) still PROVES an array. Left
            // to the decl's `int`, a reader took the buffer for a number and a
            // stored reference was never dereferenced. The local rule applies:
            // an array of cells.
            if ($erasedArray && isset($elemBad[$name]) && !self::isSuperglobalVar($name)) {
                $newT = Type::vec(Type::cell());
                $prevT = $this->globalVarTypes[$name] ?? null;
                if ($prevT === null || $prevT->exactString() !== $newT->exactString()) {
                    $this->globalVarTypes[$name] = $newT;
                    $changed = true;
                }
                continue;
            }
            if ($t === null) { continue; }
            $k = $t->kind;
            // Stores of different kinds (`$cfg = null;` at the top, an array in
            // a function) join to UNKNOWN — an erased store is never joined, so
            // UNKNOWN here is a conflict. No one raw word holds both: the decl
            // stayed the `int` it is lowered as, a pure-read scope read the
            // array pointer as a number, and no store released what it
            // overwrote. The cell is a CELL, like a `static` slot two kinds
            // share ({@see scanStaticLocalTypes}): NaN-boxed null at link time,
            // every store boxes ({@see InferNodes::collectCellStaticLocals}).
            if ($k === Type::KIND_UNKNOWN) {
                $t = Type::cell();
                $k = Type::KIND_CELL;
                $this->setGlobalCellDefault($module, '@g_' . $name,
                    new IntConst(\Compile\MemoryAbi::CELL_NULL, Type::int_()));
            }
            if ($k === Type::KIND_INT) { continue; }
            // A CONCRETE-element array global that another scope element-stores
            // a different kind into holds both: its element is a cell. The join
            // above sees only whole stores, so `$_ENV` stayed assoc[string,
            // string] under symfony's `$_ENV['SHELL_VERBOSITY'] = $int`, and
            // the next store released the raw int 1 as a string.
            $te = $t->isArray() ? $t->element : null;
            if ($te !== null && $te->kind !== Type::KIND_CELL && $te->kind !== Type::KIND_UNKNOWN) {
                $mixed = false;
                foreach ($elemAll as $ek => $et) {
                    if (!\str_starts_with($ek, $name . '#')) { continue; }
                    if (!$this->sameElemShape($te, $et)) { $mixed = true; break; }
                }
                if ($mixed) {
                    $t = $t->isAssoc()
                        ? Type::assoc($t->key ?? Type::string_(), Type::cell())
                        : Type::vec(Type::cell());
                }
            }
            $prev = $this->globalVarTypes[$name] ?? null;
            // The map outlives the run ({@see Module::$inferGlobalVarTypes}):
            // a same-kind type a later run narrowed (`vec[unknown]` → the
            // `vec[vec[int]]` NarrowReturns made concrete) must replace it.
            if ($prev === null || $prev->exactString() !== $t->exactString()) {
                $this->globalVarTypes[$name] = $t;
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * A local array whose element erased to UNKNOWN while a store writes an
     * already-CELL value into it (`$out = []; … $out[$k] = $v;` with `$v` an
     * erased foreach value). {@see coarseValueClass} can't see this: it is a
     * PRE-inference scan and `$v` is a variable read, so it classifies nothing
     * and the ≥2-distinct-kinds rule never fires on the single store. The local
     * then keeps vec[unknown], so every READ of it (`foreach ($out as $w)`) is a
     * raw i64 and `$w == $v` compares a boxed int against a boxed string BY BITS
     * — which is why array_unique stopped de-duplicating `1` against `"1"`.
     *
     * Runs after a first inference pass (when `$v` has a type) and records the
     * local so the next inferFunction seeds it vec[cell]. True when it found
     * something new — the driver re-infers.
     */
    /**
     * A BY-REF capture is ONE heap word shared by two frames, and nothing pins
     * its representation — so when the two frames disagree about what kind lives
     * there, the word is written as one thing and read as another.
     *
     * `$max = 0; $f = function ($v) use (&$max) { if ($v > $max) { $max = $v; } };`
     * is the shape. The closure body's capture local is seeded with the type
     * OBSERVED AT THE CAPTURE SITE ({@see InferNodes::inferFunction}), which is
     * right for a by-VALUE capture and wrong here: `$max` is int at the site, the
     * body stores the cell it got through a `mixed` parameter, and ONE function
     * then carries `load_local max : int` next to `store_local max <- … : cell`.
     * The outer `echo $max` printed -4222124650655744, the tagged word read raw.
     *
     * The answer is not to unbox at the store — php lets that slot become a
     * string on the next call and an unbox to int would corrupt it. Both sides
     * become a CELL instead, which is the only type that describes what the slot
     * can hold.
     *
     * ⚠ Narrow ON PURPOSE, and the narrowness is the whole design. Retyping every
     * erased by-ref parameter to cell was tried in an earlier round and SIGSEGV'd
     * the self-host, and a closure's `&$v` must otherwise stay RAW. This fires
     * only where the two frames DEMONSTRABLY disagree, so the overwhelmingly
     * common `use (&$sum)` with an int store is untouched.
     *
     * Records into `byRefCaptureCellLocals`; true when it found something new —
     * the driver re-infers, and a seed only widens, so it converges.
     */
    private function scanByRefCaptureWiden(Module $module): bool
    {
        /** @var array<int, array<string, bool>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[$i] = $this->extractByRefCaptureFacts($fn);
        }
        return $this->reduceByRefCaptureWiden($module, $factsByFn);
    }

    /**
     * The by-ref capture sites of one function, see {@see scanByRefCaptureNode}.
     * @return array<string, bool>
     */
    private function extractByRefCaptureFacts(FunctionDef $fn): array
    {
        $sites = [];
        // A prelude body is linkonce_odr and shared across modules — never
        // specialize one from this module's capture sites.
        if ($fn->isPrelude) { return $sites; }
        $skip = !$this->bodyHas($fn, Node::KIND_CLOSURE);
        if ($skip && !$this->scanVerifyOn()) { return $sites; }
        $this->scanByRefCaptureNode($fn->body, $sites);
        if ($skip) { $this->checkGateSkip('scanByRefCaptureWiden', $fn, \count($sites)); }
        return $sites;
    }

    /**
     * Reads the closure and enclosing bodies per site, so the boxing it does ({@see boxParamAtEntry}) is seen by the
     * sites after it.
     * @param array<int, array<string, bool>> $factsByFn
     */
    private function reduceByRefCaptureWiden(Module $module, array $factsByFn): bool
    {
        $byName = [];
        foreach ($module->functions as $f) { $byName[$f->name] = $f; }
        $changed = false;
        $this->rescanTouched = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $sites = $factsByFn[$i] ?? [];
            foreach ($sites as $site => $unused) {
                // Flat "closureFn#idx#local#kind" — a nested array here is the
                // known self-host miscompile hazard the other scans avoid too.
                $parts = \explode('#', $site);
                if (\count($parts) !== 5) { continue; }
                $clName = $parts[0];
                $idx = (int)$parts[1];
                $local = $parts[2];
                // A Type KIND is a STRING ('int', 'cell', 'unknown'), so it rides
                // the key as one — casting it to int silently made every kind 0
                // and the predicate compared nothing to nothing.
                $siteKind = $parts[3];
                $siteElem = $parts[4];
                $cl = $byName[$clName] ?? null;
                if ($cl === null) { continue; }
                $pn = $this->paramNameAt($cl, $idx);
                if ($pn === '') { continue; }
                // The captured word itself holds two different kinds — written by
                // the closure, or by the ENCLOSING frame (`$e = null;` captured,
                // then `$e = 3;` — the closure body was seeded null and read
                // every later value as null).
                // A name reached through `$GLOBALS['x']` keeps its module cell
                // BOXED for the second reader ({@see EmitLlvmLocals::boxForViewSlot}):
                // the closure sharing that word must read and write a cell too.
                if (\in_array($local, $module->globalsViewNames, true)
                    && !isset($this->byRefCaptureCellLocals[$clName][$pn])) {
                    $this->byRefCaptureCellLocals[$clName][$pn] = true;
                    $changed = true;
                    $this->rescanTouched[$fn->name] = true;
                    $this->rescanTouched[$clName] = true;
                }
                if ($this->byRefCaptureDisagrees($cl, $pn, $siteKind)
                    || $this->byRefCaptureDisagrees($fn, $local, $siteKind)
                    || ($siteKind === Type::KIND_UNKNOWN && $this->isByRefCapture($fn, $local))
                    || (isset($this->byRefCaptureCellLocals[$clName][$pn]) && !\in_array($local, $module->globalsViewNames, true))) {
                    if (!isset($this->byRefCaptureCellLocals[$fn->name][$local])) {
                        $this->byRefCaptureCellLocals[$fn->name][$local] = true;
                        $this->boxParamAtEntry($fn, $local);
                        $changed = true;
                    $this->rescanTouched[$fn->name] = true;
                    $this->rescanTouched[$clName] = true;
                    }
                    if (!isset($this->byRefCaptureCellLocals[$clName][$pn])) {
                        $this->byRefCaptureCellLocals[$clName][$pn] = true;
                        $changed = true;
                    $this->rescanTouched[$fn->name] = true;
                    $this->rescanTouched[$clName] = true;
                    }
                    continue;
                }
                // The word agrees, but the ARRAY it points at does not: the outer
                // frame reads elements through an erased channel (decoded as a
                // tagged cell) while the closure writes them RAW. Same slot, same
                // cure — the element channel becomes a cell on both sides, which
                // also makes the buffer allocate with a cell repr instead of being
                // stamped raw and read tagged.
                if (!$this->byRefCaptureElemDisagrees($cl, $pn, $siteKind, $siteElem)) { continue; }
                if (!isset($this->forcedCellElemLocals[$fn->name][$local])) {
                    $this->forcedCellElemLocals[$fn->name][$local] = true;
                    $this->byRefCaptureElemLocals[$fn->name][$local] = true;
                    $changed = true;
                    $this->rescanTouched[$fn->name] = true;
                    $this->rescanTouched[$clName] = true;
                }
                if (!isset($this->forcedCellElemLocals[$clName][$pn])) {
                    $this->forcedCellElemLocals[$clName][$pn] = true;
                    $this->byRefCaptureElemLocals[$clName][$pn] = true;
                    $changed = true;
                    $this->rescanTouched[$fn->name] = true;
                    $this->rescanTouched[$clName] = true;
                }
            }
        }
        return $changed;
    }

    /**
     * `$local` of `$fn` is itself a by-ref capture: handed on to a nested closure (`function () use (&$f) { return function ()
     * use (&$f) { … }; }`) with no type of its own, the word belongs to a frame neither body sees — a cell in all of them.
     */
    private function isByRefCapture(FunctionDef $fn, string $local): bool
    {
        $node = $this->closureNodeByName[$fn->name] ?? null;
        if ($node === null) { return false; }
        foreach ($node->captures as $i => $c) {
            if (($node->captureByRef[$i] ?? false) && $this->paramNameAt($fn, $i) === $local) { return true; }
        }
        return false;
    }

    /** Does the closure body store a kind into its capture param that the capture
     *  SITE does not have? UNKNOWN on either end is not a disagreement — it is an
     *  absence of information, and widening on it would fire everywhere. */
    private function byRefCaptureDisagrees(FunctionDef $cl, string $param, string $siteKind): bool
    {
        if ($siteKind === Type::KIND_UNKNOWN || $siteKind === '') { return false; }
        $kinds = [];
        $this->scanStoreLocalKinds($cl->body, $param, $kinds);
        foreach ($kinds as $k => $unused) {
            $kk = (string)$k;
            if ($kk === Type::KIND_UNKNOWN || $kk === $siteKind) { continue; }
            return true;
        }
        return false;
    }

    /**
     * The ELEMENT half of the same question: the captured word is an ARRAY both
     * frames agree on, but the closure writes elements the outer frame cannot
     * read back.
     *
     * `$a = []; $f = function () use (&$a) { $a[] = 'lit'; }; $f(); echo $a[0];`
     * — the outer local stays vec[unknown] because nothing in ITS body says
     * otherwise, so its reads decode a tagged cell, while the closure body still
     * sees a plain `string` and stores the pointer raw. `echo` printed the
     * ADDRESS. An erased element channel written from another frame is the one
     * case where neither side can narrow the other, so it becomes a cell.
     */
    private function byRefCaptureElemDisagrees(
        FunctionDef $cl,
        string $param,
        string $siteKind,
        string $siteElem,
    ): bool {
        if ($siteKind !== Type::KIND_ARRAY) { return false; }
        // A CONCRETE element on the outer side is already a shared agreement —
        // the closure body is narrowed to it through the capture seeding.
        if ($siteElem !== '' && $siteElem !== Type::KIND_UNKNOWN) { return false; }
        $kinds = [];
        $this->scanStoreElemKinds($cl->body, $param, $kinds);
        foreach ($kinds as $k => $unused) {
            $kk = (string)$k;
            if ($kk === Type::KIND_UNKNOWN || $kk === Type::KIND_CELL) { continue; }
            return true;
        }
        return false;
    }

    /**
     * Every value KIND stored into one local's ELEMENTS, as a set.
     * @param array<string,bool> $kinds Type kinds stored
     */
    private function scanStoreElemKinds(Node $n, string $name, array &$kinds): void
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT
            && $n->array->kind === Node::KIND_LOAD_LOCAL
            && $n->array->name === $name) {
            $kinds[$n->value->type->kind] = true;
        }
        foreach (Walk::children($n) as $c) { $this->scanStoreElemKinds($c, $name, $kinds); }
    }

    /**
     * Every value KIND stored into one local, as a set.
     * @param array<string,bool> $kinds Type kinds stored
     */
    private function scanStoreLocalKinds(Node $n, string $name, array &$kinds): void
    {
        if ($n->kind === Node::KIND_STORE_LOCAL && $n->name === $name) {
            $kinds[$n->value->type->kind] = true;
        }
        foreach (Walk::children($n) as $c) { $this->scanStoreLocalKinds($c, $name, $kinds); }
    }

    /**
     * Every BY-REF capture site in a body, flat: "closureFn#idx#local#kind".
     * @param array<string,bool> $sites
     */
    private function scanByRefCaptureNode(Node $n, array &$sites): void
    {
        if ($n->kind === Node::KIND_CLOSURE) {
            $clsName = $n->type->class;
            if ($clsName === null) { $clsName = ''; }
            $i = -1;
            foreach ($n->captures as $c) {
                $i = $i + 1;
                if ($clsName === '') { continue; }
                if (!($n->captureByRef[$i] ?? false)) { continue; }
                if ($c->kind !== Node::KIND_LOAD_LOCAL) { continue; }
                $ek = $c->type->element === null ? '' : (string)$c->type->element->kind;
                $sites[$clsName . '#' . (string)$i . '#' . $c->name
                       . '#' . (string)$c->type->kind . '#' . $ek] = true;
            }
        }
        foreach (Walk::children($n) as $c) { $this->scanByRefCaptureNode($c, $sites); }
    }

    private function scanLocalElemFromStores(Module $module): bool
    {
        /** @var array<int, array<string, bool>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[$i] = $this->extractLocalElemFacts($fn);
        }
        return $this->reduceLocalElemFromStores($module, $factsByFn);
    }

    /**
     * Facts of one body, flat and in first-seen order:
     *   `W|local|class`  an element class of a whole array stored into `local` (`shape` for a shaped value);
     *   `E|local`        `local` takes an element store;
     *   `F|local`        a candidate for a cell element (mixed element stores, incl. a `use` copy's capture class);
     *   `L|local`        `local` is bound to an array literal (only when there is a candidate).
     * Empty for a skipped function. Pure over `$fn`, its node types and the closure capture node; reads the
     * instance caches behind `bodyHas` / `bodyNodesOf` (and `closureNodeByName`), writes none of the scan's outputs.
     * @return array<string, bool>
     */
    private function extractLocalElemFacts(FunctionDef $fn): array
    {
        $facts = [];
        // A PRELUDE body is emitted linkonce_odr and SHARED with stdlib.o, so
        // it must never be specialized from module-local information: the
        // value type of `$out[] = $cb(...)` in array_map depends on THIS
        // module's callback, so one module would emit a vec[cell] body and
        // another a vec[string] body under the same symbol — the linker keeps
        // one and the other module's rc discipline is wrong (libmalloc abort).
        // A prelude local that needs a cell element says so at the source,
        // with a `/** @var mixed[] */` on its binding. See the prelude-linkage
        // note in docs/.
        //
        // EXCEPT a `$mono$` specialization. The whole hazard above is that a
        // shared symbol would be specialized from information another module
        // does not have — but a specialization's NAME encodes its parameter
        // shape, so every module that emits `f$mono$p0_vec_cell` infers it
        // from the same parameter types and arrives at the same body. That is
        // exactly the contract that lets Monomorphize exist at all.
        //
        // Without this, `array_merge$mono$p0_vec_cell` left `$out` a
        // `vec[unknown]`, so `$out[] = $v` took the plain `__mir_array_cow`
        // instead of `_cell` and skipped the co-owning retain — every merged
        // element was freed while the result still pointed at it (`$r[0]` read
        // back `is_array` true, `count` 0, and every symfony Table cell was
        // blank). The `@var mixed[]` annotation is NOT a substitute here: it
        // would force cell elements on the CONCRETE clones too, and the
        // compiler's own `array_merge(Type[], Type[])` sites then read boxed
        // cells as raw object pointers.
        if ($fn->isPrelude && !\str_contains($fn->name, '$mono$')) { return $facts; }
        // An IMPORTED body is compiled and linked, not ours to retype — the
        // same reason the prelude is excluded, one boundary further out.
        if ($fn->isExtern) { return $facts; }
        $whole = [];
        $elemStored = [];
        $stores = $this->bodyNodesOf($fn, 'stores');
        foreach ($stores as $sn) { $this->scanWholeStoreElemClasses($sn, $whole, $elemStored, false); }
        foreach ($whole as $name => $seen) {
            foreach ($seen as $cls => $unused) { $facts['W|' . $name . '|' . $cls] = true; }
        }
        foreach ($elemStored as $name => $unused) { $facts['E|' . $name] = true; }
        // A PARAM is the CALLER's array — its elements keep whatever
        // representation the caller built, so it is retyped only where that
        // representation is converted ({@see widenElemParam}); every other
        // candidate is a locally-CONSTRUCTED `[]`.
        if (!$this->bodyHas($fn, Node::KIND_ARRAY_LIT) && !$this->hasConvertibleElemBinding($fn)) { return $facts; }
        if (!$this->bodyHas($fn, 'se:' . Node::KIND_LOAD_LOCAL)
            && !$this->bodyHas($fn, 'se:' . Node::KIND_ARRAY_ACCESS)) { return $facts; }
        $found = [];
        foreach ($stores as $sn) { $this->scanLocalElemNode($sn, $found, false); }
        // The same erasure with two CONCRETE stores instead of a cell one:
        // `$out[] = $v` in a foreach over a vec[int] and `$out[] = $w` in a
        // foreach over a vec[string] make a genuinely mixed array, but the
        // pre-inference coarseValueClass scan sees two variable reads and
        // classifies neither, so `$out` took the first store's element and
        // the second landed RAW (a string pointer read back as int).
        $classes = [];
        foreach ($stores as $sn) { $this->scanLocalElemClasses($sn, $classes, false); }
        if ($this->scanVerifyOn()) {
            $vWhole = [];
            $vElemStored = [];
            $this->scanWholeStoreElemClasses($fn->body, $vWhole, $vElemStored);
            $vFound = [];
            $this->scanLocalElemNode($fn->body, $vFound);
            $vClasses = [];
            $this->scanLocalElemClasses($fn->body, $vClasses);
            $bad = self::scanSetDiff('whole', self::flatSet($vWhole), self::flatSet($whole))
                . self::scanSetDiff('elemStored', $vElemStored, $elemStored)
                . self::scanSetDiff('found', $vFound, $found)
                . self::scanSetDiff('classes', self::flatSet($vClasses), self::flatSet($classes));
            if ($bad !== '') {
                throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: scanLocalElemFromStores replay differs from the walk in '
                    . $fn->name . ':' . $bad);
            }
        }
        foreach ($classes as $name => $seen) {
            // A `use ($a)` copy holds the capture site's elements too.
            $cap = $this->valueCaptureElemClass($fn, $name);
            if ($cap !== '') { $seen[$cap] = true; }
            if (\count($seen) >= 2) { $found[$name] = true; }
        }
        // The literal walk only answers for a candidate.
        if ($found === []) { return $facts; }
        $lits = [];
        foreach ($stores as $sn) { $this->scanArrayLitLocals($sn, $lits, false); }
        if ($this->scanVerifyOn()) {
            $vLits = [];
            $this->scanArrayLitLocals($fn->body, $vLits);
            $bad = self::scanSetDiff('lits', $vLits, $lits);
            if ($bad !== '') {
                throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: scanArrayLitLocals replay differs from the walk in '
                    . $fn->name . ':' . $bad);
            }
        }
        foreach ($found as $name => $unused) { $facts['F|' . $name] = true; }
        foreach ($lits as $name => $unused) { $facts['L|' . $name] = true; }
        return $facts;
    }

    /**
     * @param array<int, array<string, bool>> $factsByFn
     */
    private function reduceLocalElemFromStores(Module $module, array $factsByFn): bool
    {
        $changed = false;
        $this->lastInferenceChangedFunctions = [];
        $postMono = $module->hasPassApplied(Monomorphize::NAME);
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $facts = $factsByFn[$i] ?? [];
            if ($facts === []) { continue; }
            /** @var array<string, array<string, bool>> $whole */
            $whole = [];
            /** @var array<string, bool> $elemStored */
            $elemStored = [];
            /** @var array<string, bool> $found */
            $found = [];
            /** @var array<string, bool> $lits */
            $lits = [];
            foreach ($facts as $ek => $unused) {
                $k = \substr($ek, 0, 1);
                $rest = \substr($ek, 2);
                if ($k === 'W') {
                    $cut = \strpos($rest, '|');
                    $whole[\substr($rest, 0, $cut)][\substr($rest, $cut + 1)] = true;
                } elseif ($k === 'E') {
                    $elemStored[$rest] = true;
                } elseif ($k === 'F') {
                    $found[$rest] = true;
                } else {
                    $lits[$rest] = true;
                }
            }
            // WHOLE-array stores that disagree on the element repr: `$p = f()`
            // (vec[string]) then, on a branch, `$p = g($p)` (vec[cell]). The
            // merge erased the slot to vec[unknown], the next `$p[$k] = 's'`
            // re-narrowed it to vec[string], and the cell buffer g() built was
            // read as raw string pointers (SIGSEGV). A cell element makes every
            // such store convert its value ({@see InferNodes::inferStoreLocal},
            // forward-cellify), so one slot holds one repr on every path. A local
            // only: a param's arrival repr is the caller's.
            //
            // After Monomorphize the disagreement can first appear: a bare
            // `: array` return is typed only by the full NarrowReturns (#376,
            // #384). There the slot is forced only where an ELEMENT store would
            // re-narrow the erased join — a local that is just reassigned and
            // read keeps its per-path types — and a call already bound to a
            // concrete element takes the cell slot through the de-cellify
            // argument boundary ({@see EmitLlvmCalls::emitArgCollectingLitElems}).
            foreach ($whole as $name => $seen) {
                if (\count($seen) < 2 || isset($seen['shape'])) { continue; }
                if ($postMono && !isset($elemStored[$name])) { continue; }
                if (isset($this->forcedCellElemLocals[$fn->name][$name])) { continue; }
                $isParam = false;
                foreach ($fn->params as $prm) { if ($prm->name === $name) { $isParam = true; } }
                if ($isParam) { continue; }
                $this->forcedCellElemLocals[$fn->name][$name] = true;
                $this->lastInferenceChangedFunctions[$fn->name] = true;
                $changed = true;
            }
            if ($found === []) { continue; }
            if ($this->forceOwnedElemLocals($fn, $found, $lits)) { $changed = true; }
        }
        return $changed;
    }

    /**
     * Post-inference value CLASSES stored into each local array, keyed by local
     * name. Same classing as the pre-inference {@see coarseValueClass} — but
     * read off the INFERRED type, so a variable read counts too, and together
     * with the class the array already holds. An erased value contributes
     * nothing; a cell is a class of its own. A store into a cell-element array
     * is already right.
     *
     * @param array<string, array<string,bool>> $out
     */
    private function scanLocalElemClasses(Node $n, array &$out, bool $deep = true): void
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            $base = $se->array->type;
            if ($se->array->kind === Node::KIND_LOAD_LOCAL
                && !($base->isArray() && $base->element !== null && $base->element->kind === Type::KIND_CELL)) {
                $cls = $this->typeValueClass($se->value->type);
                if ($cls !== '') { $out[$se->array->name][$cls] = true; }
                // The class the array already holds (its literal's, an earlier
                // branch's): `$f = [1.5]; $f[] = $i` is mixed with one store.
                if ($base->isArray() && $base->element !== null) {
                    $cur = $this->typeValueClass($base->element);
                    if ($cur !== '') { $out[$se->array->name][$cur] = true; }
                }
            }
        }
        if ($deep) { foreach (Walk::children($n) as $c) { $this->scanLocalElemClasses($c, $out); } }
    }

    /**
     * Element classes of the whole arrays stored into each local (`$x = <array>`),
     * keyed by local name; 'shape' marks a shaped value, whose fields are its own
     * contract. An erased element says nothing and is skipped. `$elemStored`
     * collects the locals that also take an element store (`$x[$k] = v`).
     *
     * @param array<string, array<string,bool>> $out
     * @param array<string, bool> $elemStored
     */
    private function scanWholeStoreElemClasses(Node $n, array &$out, array &$elemStored, bool $deep = true): void
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT && $n->array->kind === Node::KIND_LOAD_LOCAL) {
            $elemStored[$n->array->name] = true;
        }
        if ($n->kind === Node::KIND_STORE_LOCAL) {
            $vt = $n->value->type;
            if ($vt->isArray()) {
                if ($vt->hasShape()) {
                    $out[$n->name]['shape'] = true;
                } elseif ($vt->element !== null) {
                    $cls = $this->typeValueClass($vt->element);
                    if ($cls !== '') { $out[$n->name][$cls] = true; }
                }
            }
        }
        if ($deep) { foreach (Walk::children($n) as $c) { $this->scanWholeStoreElemClasses($c, $out, $elemStored); } }
    }

    /** The {@see coarseValueClass} class of an INFERRED type, or '' when the type
     *  carries no repr commitment (unknown / void). A cell is its own class: a
     *  raw element array cannot hold one. */
    private function typeValueClass(Type $t): string
    {
        $k = $t->kind;
        if ($k === Type::KIND_INT) { return 'int'; }
        if ($k === Type::KIND_FLOAT) { return 'float'; }
        if ($k === Type::KIND_STRING) { return 'string'; }
        if ($k === Type::KIND_BOOL) { return 'bool'; }
        if ($k === Type::KIND_NULL) { return 'null'; }
        if ($t->isArray()) { return 'array'; }
        if ($k === Type::KIND_OBJ) { return 'obj'; }
        if ($k === Type::KIND_CELL) { return 'cell'; }
        return '';
    }

    /**
     * `array_unshift($local, 's', 2, null)` — a MIXED prepend into a local the
     * function itself built. The array is genuinely heterogeneous, so its
     * element has to be a cell before either end is emitted.
     *
     * A codegen builtin carries no signature, so none of the by-ref scans see
     * this call: {@see scanByRefElemWiden} reads the CALLEE's body and there is
     * no body to read. {@see InferCalls::inferUnshiftElem} refines the local
     * mid-pass, which is enough for a HOMOGENEOUS prepend (store and read stay
     * raw together) and NOT enough here — the argument node was typed before the
     * refinement, so the emitter saw `vec[int]` and stored raw while every later
     * read saw `vec[cell]` and decoded a tag. Seeding through
     * `forcedCellElemLocals` instead makes the driver re-infer, so both ends
     * agree.
     *
     * The container's CURRENT element counts as one of the classes: `$c = [1]`
     * then `array_unshift($c, 's')` is mixed even though the call contributes a
     * single kind.
     */
    private function scanUnshiftElemWiden(Module $module): bool
    {
        /** @var array<int, array<string, bool>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[$i] = $this->extractUnshiftFacts($fn);
        }
        return $this->reduceUnshiftElemWiden($module, $factsByFn);
    }

    /**
     * `C|local|class` for every value class prepended into `local` (plus the container's own element class), in
     * first-seen order, and `L|local` for each local bound to an array literal. Empty for a function that is
     * skipped or calls no `array_unshift`. Pure over `$fn` and its node types (`bodyHas` reads the per-body kind cache).
     * @return array<string, bool>
     */
    private function extractUnshiftFacts(FunctionDef $fn): array
    {
        $facts = [];
        // Same two exclusions as {@see scanLocalElemFromStores}: a shared
        // prelude body must not be specialized from module-local facts, and
        // an imported body is not ours to retype.
        if ($fn->isPrelude && !\str_contains($fn->name, '$mono$')) { return $facts; }
        if ($fn->isExtern) { return $facts; }
        $skip = !$this->bodyHas($fn, 'call:array_unshift');
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        $classes = [];
        $this->scanUnshiftClasses($fn->body, $classes);
        if ($skip) {
            $this->checkGateSkip('scanUnshiftElemWiden', $fn, \count($classes));
            return $facts;
        }
        $lits = [];
        $this->scanArrayLitLocals($fn->body, $lits);
        foreach ($classes as $name => $seen) {
            foreach ($seen as $cls => $unused) { $facts['C|' . $name . '|' . $cls] = true; }
        }
        foreach ($lits as $name => $unused) { $facts['L|' . $name] = true; }
        return $facts;
    }

    /**
     * @param array<int, array<string, bool>> $factsByFn
     */
    private function reduceUnshiftElemWiden(Module $module, array $factsByFn): bool
    {
        $changed = false;
        $this->lastInferenceChangedFunctions = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $facts = $factsByFn[$i] ?? [];
            if ($facts === []) { continue; }
            /** @var array<string, array<string, bool>> $classes */
            $classes = [];
            /** @var array<string, bool> $lits */
            $lits = [];
            foreach ($facts as $ek => $unused) {
                $rest = \substr($ek, 2);
                if (\substr($ek, 0, 1) === 'L') { $lits[$rest] = true; continue; }
                $cut = \strpos($rest, '|');
                $classes[\substr($rest, 0, $cut)][\substr($rest, $cut + 1)] = true;
            }
            /** @var array<string, bool> $found */
            $found = [];
            foreach ($classes as $name => $seen) {
                // A lone `null` also forces a cell — raw 0 and box_null differ,
                // the reason spelled out in {@see InferNodes} at the
                // assocValClasses seed.
                if (\count($seen) < 2 && !isset($seen['null'])) { continue; }
                $found[$name] = true;
            }
            if ($this->forceOwnedElemLocals($fn, $found, $lits)) { $changed = true; }
        }
        return $changed;
    }

    /**
     * Force each of `$found` (in order) to a cell element where this function owns the repr
     * ({@see ownsElemRepr}) and it is not forced yet; true when any was newly forced.
     * @param array<string, bool> $found
     * @param array<string, bool> $lits
     */
    private function forceOwnedElemLocals(FunctionDef $fn, array $found, array $lits): bool
    {
        $changed = false;
        $skip = [];
        foreach ($fn->params as $prm) { $skip[$prm->name] = true; }
        foreach ($found as $name => $unused) {
            if (isset($this->forcedCellElemLocals[$fn->name][$name])) { continue; }
            if (!$this->ownsElemRepr($fn, $name, $skip, $lits)) { continue; }
            $this->forcedCellElemLocals[$fn->name][$name] = true;
            $this->lastInferenceChangedFunctions[$fn->name] = true;
            $changed = true;
        }
        return $changed;
    }

    /**
     * A local whose INNER arrays receive a nested store of a kind they have no
     * representation for — `$tokens[$i][4] = true` into a `string[]` token
     * (symfony's RouteCompiler under the `utf8` option): the bool landed raw in
     * a string buffer and the next reader dereferenced it. The outer element
     * becomes a cell, so each inner array is reached through its own tag and
     * the store converts it. Records into `forcedCellElemLocals` like
     * {@see scanUnshiftElemWiden}; true when it found something new.
     */
    private function scanNestedElemStoreWiden(Module $module): bool
    {
        /** @var array<int, array<string, bool>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $factsByFn[$i] = $this->extractNestedStoreFacts($fn);
        }
        return $this->reduceNestedElemStoreWiden($module, $factsByFn);
    }

    /**
     * `F|local` for each local with a foreign nested store, in first-seen order; `L|local` for each local bound
     * to an array literal (only when there is a candidate). Pure over `$fn` and its node types.
     * @return array<string, bool>
     */
    private function extractNestedStoreFacts(FunctionDef $fn): array
    {
        $facts = [];
        if ($fn->isPrelude && !\str_contains($fn->name, '$mono$')) { return $facts; }
        if ($fn->isExtern) { return $facts; }
        $skip = !$this->bodyHas($fn, 'se:' . Node::KIND_ARRAY_ACCESS);
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        $found = [];
        $this->scanNestedForeignStores($fn->body, $found);
        if ($skip) { $this->checkGateSkip('scanNestedElemStoreWiden', $fn, \count($found)); }
        if ($found === []) { return $facts; }
        $lits = [];
        $this->scanArrayLitLocals($fn->body, $lits);
        foreach ($found as $name => $unused) { $facts['F|' . $name] = true; }
        foreach ($lits as $name => $unused) { $facts['L|' . $name] = true; }
        return $facts;
    }

    /**
     * @param array<int, array<string, bool>> $factsByFn
     */
    private function reduceNestedElemStoreWiden(Module $module, array $factsByFn): bool
    {
        $changed = false;
        $this->lastInferenceChangedFunctions = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $facts = $factsByFn[$i] ?? [];
            if ($facts === []) { continue; }
            /** @var array<string, bool> $found */
            $found = [];
            /** @var array<string, bool> $lits */
            $lits = [];
            foreach ($facts as $ek => $unused) {
                if (\substr($ek, 0, 1) === 'F') { $found[\substr($ek, 2)] = true; } else { $lits[\substr($ek, 2)] = true; }
            }
            if ($this->forceOwnedElemLocals($fn, $found, $lits)) { $changed = true; }
        }
        return $changed;
    }

    /** Locals `$x` with a `$x[…][…] = v` whose `v` kind differs from the inner array's concrete element. @param array<string,bool> $out */
    private function scanNestedForeignStores(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT && $n->array->kind === Node::KIND_ARRAY_ACCESS
            && $n->array->array->kind === Node::KIND_LOAD_LOCAL) {
            $inner = $n->array->type;
            $ek = $inner->isArray() && $inner->element !== null ? $inner->element->kind : Type::KIND_UNKNOWN;
            $vk = $n->value->type->kind;
            if ($ek !== Type::KIND_UNKNOWN && $ek !== Type::KIND_CELL
                && $vk !== Type::KIND_UNKNOWN && $vk !== Type::KIND_CELL && $vk !== $ek) {
                $out[$n->array->array->name] = true;
            }
        }
        foreach (Walk::children($n) as $c) { $this->scanNestedForeignStores($c, $out); }
    }

    /** Value classes prepended into each local by `array_unshift`, plus the
     *  container's own current element class. @param array<string, array<string,bool>> $out */
    private function scanUnshiftClasses(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_CALL && \count($n->args) >= 2) {
            $fname = $n->function;
            $bs = \strrpos($fname, '\\');
            if ($bs !== false) { $fname = \substr($fname, $bs + 1); }
            $arr = $n->args[0];
            if ($fname === 'array_unshift' && $arr->kind === Node::KIND_LOAD_LOCAL) {
                $name = $arr->name;
                $cur = $arr->type->element ?? null;
                if ($cur !== null) {
                    $c = $this->typeValueClass($cur);
                    if ($c !== '') { $out[$name][$c] = true; }
                }
                $i = 1;
                while ($i < \count($n->args)) {
                    $a = $n->args[$i];
                    $vt = $a->kind === Node::KIND_SPREAD
                        ? ($a->type->element ?? Type::cell())
                        : $a->type;
                    $c = $this->typeValueClass($vt);
                    if ($c !== '') { $out[$name][$c] = true; }
                    $i = $i + 1;
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->scanUnshiftClasses($c, $out); }
    }

    /** Locals assigned an array LITERAL in this body — the ones whose element
     *  representation this function itself owns. @param array<string,bool> $out */
    private function scanArrayLitLocals(Node $n, array &$out, bool $deep = true): void
    {
        if ($n->kind === Node::KIND_STORE_LOCAL && $n->value->kind === Node::KIND_ARRAY_LIT) {
            $out[$n->name] = true;
        }
        if ($deep) { foreach (Walk::children($n) as $c) { $this->scanArrayLitLocals($c, $out); } }
    }

    /**
     * A LOCAL array handed BY-REF to a callee that APPENDS a FOREIGN element —
     * one the caller's buffer has no representation for:
     *
     *     function push_str(array &$arr): void { $arr[] = 'tail'; }
     *     $a = [1,2,3]; push_str($a);          // [3] => 4365925320
     *
     * This is NOT erasure. Monomorphize specializes the by-ref param to the
     * caller's `vec[int]` (by-ref IS specializable — the sorts depend on it),
     * and the body then writes a RAW string pointer into an int-repr buffer.
     * A by-ref param is only safely narrowed when the callee MOVES elements the
     * caller already put there; introducing a new element repr breaks the deal.
     *
     * The fix belongs on the CALLER: a local whose buffer is about to receive a
     * foreign element is a mixed array, so seed its element CELL and both sides
     * agree (Monomorphize then specializes the param to `vec[cell]`, which is
     * exactly right). Retyping the callee instead leaves the caller reading its
     * own buffer as `vec[int]` — the output stays wrong.
     *
     * Precision is the whole problem: gating on "callee param is erased" would
     * widen every array passed to `sort()` to a cell (perf + the rc discipline
     * of a prelude body). {@see foreignElemStores} answers the narrow question —
     * does the body store a value that came from NEITHER the array itself nor
     * another param (which Monomorphize co-specializes)?
     *
     * Records into `forcedCellElemLocals` like {@see scanLocalElemFromStores};
     * true when it found something new — the driver re-infers.
     */
    private function scanByRefElemWiden(Module $module): bool
    {
        $this->rescanTouched = [];
        $this->indexRefParamFns();
        /** @var array<int, array<string, bool>> $tokFacts */
        $tokFacts = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $facts = $this->extractForeignTokenFacts($fn);
            if ($facts !== []) { $tokFacts[$i] = $facts; }
        }
        $foreign = $this->buildForeignElemMap($module, $tokFacts);
        if (\count($foreign) === 0) { return false; }
        // Keyed `callee#argIndex`: a body that calls none of these callees (and
        // holds no closure, whose by-ref captures key as `__closure_N#i`) has
        // no argument for {@see collectByRefSinks} to find.
        /** @var array<string, bool> $foreignCallees */
        $foreignCallees = [];
        foreach ($foreign as $fk => $unused) {
            $cut = \strrpos($fk, '#');
            if ($cut !== false) { $foreignCallees['callf:' . \substr($fk, 0, $cut)] = true; }
        }
        // A method callee is reached by a static, method or `new` call: keyed by the method NAME (the receiver
        // class is a matter of types, which the cached body-kind set does not know).
        foreach ($this->classes as $cn => $cd) {
            foreach ($cd->methodNames as $mm => $unused) {
                if (isset($foreignCallees['callf:' . $cn . '__' . $mm])) { $foreignCallees['callm:' . $mm] = true; }
            }
        }
        /** @var array<int, array<string, bool|Type>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $i => $fn) {
            // A prelude body is linkonce_odr and shared across modules — never
            // specialize one from this module's call sites ({@see scanCallSiteRefParams}).
            if ($fn->isPrelude) { continue; }
            // Nor an imported one, whose body lives in a dependency's `.o`.
            if ($fn->isExtern) { continue; }
            $facts = $this->extractByRefSinkFacts($fn, $foreign, $foreignCallees);
            if ($facts !== []) { $factsByFn[$i] = $facts; }
        }
        return $this->reduceByRefElemWiden($module, $factsByFn, $foreign);
    }

    /**
     * Ordered by-ref sinks of one body, a call argument or a closure capture that is a plain local of a known element type:
     * `N|callee#idx|local|sib0|sib1|…` → the local's type, `sibK` = `kind:elem:spread` of what the site hands to param K
     * (`elem` its element's kind, its own when it has none; `spread` = `s` for a pack of unknown kind built from a
     * spread); then `L|local` for each local bound to an array literal. `$foreign` only skips: a sink nothing appends to has
     * no fact the reduce would keep, and `$foreignCallees` skips the bodies that call none of its callees.
     * @param array<string, array<string, bool>> $foreign
     * @param array<string, bool> $foreignCallees
     * @return array<string, bool|Type>
     */
    private function extractByRefSinkFacts(FunctionDef $fn, array $foreign, array $foreignCallees): array
    {
        /** @var array<string, bool|Type> $facts */
        $facts = [];
        $skip = !$this->bodyHas($fn, Node::KIND_CLOSURE) && !$this->bodyHas($fn, Node::KIND_INVOKE)
            && !$this->bodyHasAnyOf($fn, $foreignCallees);
        if ($skip && !$this->scanVerifyOn()) { return $facts; }
        foreach ($this->bodyNodesOf($fn, 'byref') as $bn) { $this->collectByRefSinks($bn, $foreign, $facts, false); }
        if ($skip) { $this->checkGateSkip('scanByRefElemWiden', $fn, \count($facts)); }
        if ($this->scanVerifyOn()) {
            /** @var array<string, bool|Type> $walked */
            $walked = [];
            $this->collectByRefSinks($fn->body, $foreign, $walked);
            if (\implode("\n", \array_keys($walked)) !== \implode("\n", \array_keys($facts))) {
                throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: scanByRefElemWiden replay differs from the walk in '
                    . $fn->name);
            }
        }
        // The literal walk only answers for a candidate — most bodies have
        // none, and this scan runs twice per InferTypes run.
        if ($facts === []) { return $facts; }
        $lits = [];
        $this->scanArrayLitLocals($fn->body, $lits);
        foreach ($lits as $name => $unused) { $facts['L|' . $name] = true; }
        return $facts;
    }

    /**
     * Reads the callee params live ({@see widenIfForeign}): a by-ref param {@see ownsElemRepr} retyped here is seen by the
     * functions after it.
     * @param array<int, array<string, bool|Type>> $factsByFn
     * @param array<string, array<string, bool>> $foreign
     */
    private function reduceByRefElemWiden(Module $module, array $factsByFn, array $foreign): bool
    {
        $changed = false;
        foreach ($module->functions as $i => $fn) {
            if ($fn->isExtern) { continue; }
            $facts = $factsByFn[$i] ?? [];
            if ($facts === []) { continue; }
            // A locally-CONSTRUCTED `[]` is ours to retype; a param only where
            // its representation is converted ({@see widenElemParam}).
            /** @var array<string, bool> $found */
            $found = [];
            /** @var array<string, Type> $adopt local → the param type it is handed to */
            $adopt = [];
            /** @var array<string, bool> $lits */
            $lits = [];
            foreach ($facts as $ek => $t) {
                if ($t instanceof Type) {
                    $this->widenIfForeign(\explode('|', $ek), $t, $foreign, $found, $adopt);
                } else {
                    $lits[\substr($ek, 2)] = true;
                }
            }
            if ($found === [] && $adopt === []) { continue; }
            $skip = [];
            foreach ($fn->params as $prm) { $skip[$prm->name] = true; }
            foreach ($found as $name => $unused) {
                if (isset($this->byRefCellElemLocals[$fn->name][$name])) { continue; }
                if (!$this->ownsElemRepr($fn, $name, $skip, $lits)) { continue; }
                $this->byRefCellElemLocals[$fn->name][$name] = true;
                $this->rescanTouched[$fn->name] = true;
                $changed = true;
            }
            // A `[]`-built local handed by reference to a param of a concrete element (no clone: the callee writes that
            // representation) takes the param's type, as a `@var` would: widened to cells instead, it was converted into
            // the call and back out of it, per call
            foreach ($adopt as $name => $pt) {
                $ak = $fn->name . "\0" . $name;
                if (isset($found[$name]) || isset($this->byRefCellElemLocals[$fn->name][$name]) || isset($this->byRefAdoptLocals[$ak])
                    || isset($skip[$name]) || !isset($lits[$name])) { continue; }
                $this->byRefAdoptLocals[$ak] = $pt;
                $this->rescanTouched[$fn->name] = true;
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * What each by-ref array param can have APPENDED to it, as a flat token set
     * per `"fn#idx"`. Flat on purpose — a nested `array<int, Type>` is a known
     * self-host miscompile hazard ({@see Monomorphize::specialize}). Tokens:
     *
     *   `k:<kind>`      a FIXED kind — a literal, a concat, a call result;
     *   `p:<idx>:<f>`   the value comes from param `idx` (`f=1`: through an
     *                   element read, so the caller's ELEMENT kind is what lands);
     *   `v:<idx>:<f>`   the same for a VARIADIC pack — every trailing arg counts.
     *
     * A param source is not a foreign kind by itself: `array_push(array &$arr,
     * mixed ...$values)` appends whatever the caller passed, so only the call
     * site can tell whether that fits the caller's buffer.
     *
     * Fixpoint, because the hand-off is transitive: `outer(array &$a){ inner($a); }`
     * appends whatever `inner` appends.
     *
     * @param array<int, array<string, bool>> $tokFacts {@see extractForeignTokenFacts} per function
     * @return array<string, array<string,bool>>
     */
    private function buildForeignElemMap(Module $module, array $tokFacts): array
    {
        $map = [];
        foreach (\Compile\Native\NativeLib::$from === [] ? [] : $module->functions as $fn) {
            // a native library's body is not to be seen here: anything, where it was compiled for an array of cells
            foreach (isset(\Compile\Native\NativeLib::$from[$fn->name]) ? $fn->params : [] as $i => $p) {
                if ($p->byRef && !$p->variadic && $p->type->isArray() && ($p->type->element->kind ?? '') === Type::KIND_CELL) {
                    $map[$fn->name . '#' . (string)$i] = ['k:' . Type::KIND_CELL => true];
                }
            }
        }
        $guard = 0;
        $changed = true;
        while ($changed && $guard < 4) {
            $changed = false;
            $guard = $guard + 1;
            foreach ($module->functions as $i => $fn) {
                if ($fn->isExtern) { continue; }
                $facts = $tokFacts[$i] ?? [];
                if ($facts === []) { continue; }
                $idx = -1;
                foreach ($fn->params as $p) {
                    $idx = $idx + 1;
                    if (!$p->byRef || $p->variadic) { continue; }
                    $key = $fn->name . '#' . (string)$idx;
                    $tok = $this->foreignElemTokens($facts, $idx, $map);
                    if (\count($tok) === 0) { continue; }
                    if (\count($tok) !== \count($map[$key] ?? [])) { $changed = true; }
                    $map[$key] = $tok;
                }
            }
        }
        return $map;
    }

    /**
     * What one body appends to each of its by-ref array params `idx`: `T|idx|token` (a token of
     * {@see buildForeignElemMap}), and `H|idx|callee#pos|arg0|arg1|…` where it hands the param on to `callee`, with what the
     * site passes at each callee param in THIS body's terms — `m` our own array (a move), `p:<i>:<f>` / `v:<i>:<f>` a value out of our
     * param `i`, `k:<kind>:<elem kind>` any other value.
     *
     * A store is EXEMPT when its value came out of the array itself — directly (`$arr[$k] = $arr[$l]`) or through
     * a local filled from it (`$tmp[] = $arr[$i]` … `$arr[$k] = $tmp[$l]`, the
     * merge buffer every sort uses). That exemption is the whole reason the sort
     * family stays off the widening path.
     *
     * @return array<string, bool>
     */
    private function extractForeignTokenFacts(FunctionDef $fn): array
    {
        $facts = [];
        /** @var array<string, int> $refs */
        $refs = [];
        /** @var array<string, int> $paramIdx */
        $paramIdx = [];
        /** @var array<string, bool> $paramVariadic */
        $paramVariadic = [];
        $i = -1;
        foreach ($fn->params as $prm) {
            $i = $i + 1;
            $paramIdx[$prm->name] = $i;
            $paramVariadic[$prm->name] = $prm->variadic;
            if ($prm->byRef && !$prm->variadic) { $refs[$prm->name] = $i; }
        }
        if ($refs === []) { return $facts; }
        if ($this->bodyHas($fn, Node::KIND_REF_ALIAS)) { $refs = $this->aliasedRefs($fn->body, $refs); }
        $origin = $this->elemOrigins($fn);
        foreach ($this->bodyNodesOf($fn, 'byref') as $bn) {
            $this->collectForeignTokens($bn, $refs, $origin, $paramIdx, $paramVariadic, $facts, false);
        }
        if ($this->scanVerifyOn()) {
            $walked = [];
            $this->collectForeignTokens($fn->body, $refs, $origin, $paramIdx, $paramVariadic, $walked);
            $bad = self::scanSetDiff('tokens', $walked, $facts);
            if ($bad !== '') {
                throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: extractForeignTokenFacts replay differs from the walk in '
                    . $fn->name . ':' . $bad);
            }
        }
        return $facts;
    }

    /**
     * `$refs` and every name `$body` aliases to one of them (`$e = &$arr;`, transitively), under the same param index.
     * @param array<string, int> $refs
     * @return array<string, int>
     */
    private function aliasedRefs(Node $body, array $refs): array
    {
        /** @var RefAlias_[] $aliases */
        $aliases = [];
        /** @var Node[] $st */
        $st = [$body];
        while ($st !== []) {
            $n = \array_pop($st);
            if ($n instanceof RefAlias_) { $aliases[] = $n; }
            foreach (Walk::children($n) as $c) { $st[] = $c; }
        }
        $grew = true;
        while ($grew) {
            $grew = false;
            foreach ($aliases as $al) {
                if (isset($refs[$al->source]) && !isset($refs[$al->target])) { $refs[$al->target] = $refs[$al->source]; $grew = true; }
            }
        }
        return $refs;
    }

    /**
     * The append tokens of by-ref param `$idx`. The hand-off is transitive: `outer(array &$a){ inner($a); }` appends
     * whatever `inner` appends, so the callee's tokens are re-expressed through what the site passes — a value handed over out
     * of our own array is still a move, not a foreign append.
     * @param array<string, bool> $facts {@see extractForeignTokenFacts}
     * @param array<string, array<string,bool>> $map
     * @return array<string,bool>
     */
    private function foreignElemTokens(array $facts, int $idx, array $map): array
    {
        $tokens = [];
        foreach ($facts as $ek => $unusedF) {
            $f = \explode('|', $ek);
            if ((int)$f[1] !== $idx) { continue; }
            if ($f[0] === 'T') { $tokens[$f[2]] = true; continue; }
            foreach ($map[$f[2]] ?? [] as $tok => $unused) {
                if (\str_starts_with($tok, 'k:')) { $tokens[$tok] = true; continue; }
                $parts = \explode(':', $tok);
                $j = (int)$parts[1] + 3;
                if ($j >= \count($f)) { continue; }
                $arg = \explode(':', $f[$j]);
                if ($arg[0] === 'm') { continue; }
                if ($arg[0] === 'k') {
                    $ak = $parts[2] === '1' ? $arg[2] : $arg[1];
                    if ($ak !== Type::KIND_UNKNOWN && $ak !== Type::KIND_VOID) { $tokens['k:' . $ak] = true; }
                    continue;
                }
                $tokens[$arg[0] . ':' . $arg[1] . ':' . (($parts[2] === '1' || $arg[2] === '1') ? '1' : '0')] = true;
            }
        }
        return $tokens;
    }

    /**
     * local name → "<param name>|<0|1 through an element read>" for one body.
     * @return array<string, string>
     */
    private function elemOrigins(FunctionDef $fn): array
    {
        $origin = [];
        foreach ($fn->params as $prm) { $origin[$prm->name] = $prm->name . '|0'; }
        $guard = 0;
        $nodes = $this->bodyNodesOf($fn, 'byref');
        while ($guard < 3) {
            $added = false;
            foreach ($nodes as $bn) {
                if ($this->spreadElemOrigin($bn, $origin, false)) { $added = true; }
            }
            if (!$added) { break; }
            $guard = $guard + 1;
        }
        if ($this->scanVerifyOn()) {
            $vOrigin = [];
            foreach ($fn->params as $prm) { $vOrigin[$prm->name] = $prm->name . '|0'; }
            $vGuard = 0;
            while ($vGuard < 3 && $this->spreadElemOrigin($fn->body, $vOrigin)) { $vGuard = $vGuard + 1; }
            $bad = self::scanStrMapDiff('origin', $vOrigin, $origin);
            if ($bad !== '') {
                throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: elemOrigins replay differs from the walk in '
                    . $fn->name . ':' . $bad);
            }
        }
        return $origin;
    }

    /** One round of origin flow: a local filled out of a param-derived array (or
     *  bound by a foreach over one) carries that param's elements.
     *  @param array<string,string> $origin */
    private function spreadElemOrigin(Node $n, array &$origin, bool $deep = true): bool
    {
        $added = false;
        if ($n->kind === Node::KIND_STORE_LOCAL) {
            if (!isset($origin[$n->name])) {
                $o = $this->originOf($n->value, $origin);
                if ($o !== null) { $origin[$n->name] = $o; $added = true; }
            }
        } elseif ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_LOAD_LOCAL && !isset($origin[$se->array->name])) {
                $o = $this->originOf($se->value, $origin);
                if ($o !== null) { $origin[$se->array->name] = $o; $added = true; }
            }
        } elseif ($n->kind === Node::KIND_FOREACH) {
            $fe = $n;
            $o = $this->originOf($fe->array, $origin);
            if ($o !== null && !isset($origin[$fe->valueVar])) {
                $parts = \explode('|', $o);
                $origin[$fe->valueVar] = $parts[0] . '|1';   // a foreach value IS an element
                $added = true;
            }
        }
        if ($deep) { foreach (Walk::children($n) as $c) {
            if ($this->spreadElemOrigin($c, $origin)) { $added = true; }
        } }
        return $added;
    }

    /** A by-value param of `$fn` whose declared type is concrete — a variadic pack
     *  included: it arrives as the raw vec the caller packed. */
    private function paramArrivesRaw(FunctionDef $fn, string $name): bool
    {
        foreach ($fn->params as $p) {
            if ($p->name !== $name) { continue; }
            if ($p->byRef) { return false; }
            $k = $p->type->kind;
            return $k !== Type::KIND_CELL && $k !== Type::KIND_UNKNOWN;
        }
        return false;
    }

    /**
     * A by-value PARAM whose slot a by-ref sink made a cell still arrives in
     * its declared representation, so the slot turns cell at one entry store:
     * `function run(string $s) { inc($s); }` with `inc(?int &$c)` typed every
     * read of `$s` cell while the slot held the raw string — var_dump faulted.
     */
    private function boxParamAtEntry(FunctionDef $fn, string $name): void
    {
        if ($fn->isExtern || !$this->paramArrivesRaw($fn, $name)) { return; }
        $this->touchBody($fn->name);
        foreach ($fn->body->stmts as $s) {
            if ($s->kind !== Node::KIND_STORE_LOCAL || $s->name !== $name) { continue; }
            $v = $s->value;
            if ($v instanceof \Compile\Mir\LoadLocal && $v->arriving) { return; }
        }
        $pt = Type::cell();
        foreach ($fn->params as $p) {
            if ($p->name === $name) { $pt = $p->type; }
        }
        $arg = new \Compile\Mir\LoadLocal($name, $pt);
        $arg->arriving = true;
        $entry = new \Compile\Mir\StoreLocal($name, $arg, Type::cell());
        $fn->body->stmts = \array_merge([$entry], $fn->body->stmts);
    }

    /** The `__closure_N` an invoke calls when its callee's type names one,
     *  '' when the target is not statically known. */
    private function invokedClosureName(Node $n): string
    {
        $iv = $n;
        $ct = $iv->callee->type;
        if ($ct->kind !== Type::KIND_OBJ || $ct->class === null) { return ''; }
        $cname = $ct->class;
        if (!\str_starts_with($cname, '__closure_') || !isset($this->closureNodeByName[$cname])) { return ''; }
        return $cname;
    }

    /** A node whose value is computed, never one of its operands passed on. */
    private function makesNewValue(string $k): bool
    {
        return $k === Node::KIND_CALL || $k === Node::KIND_METHOD_CALL
            || $k === Node::KIND_STATIC_CALL || $k === Node::KIND_INVOKE
            || $k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL
            || $k === Node::KIND_DIV || $k === Node::KIND_MOD || $k === Node::KIND_NEG
            || $k === Node::KIND_NOT || $k === Node::KIND_BITOP || $k === Node::KIND_BITNOT
            || $k === Node::KIND_CONCAT || $k === Node::KIND_CMP || $k === Node::KIND_SPACESHIP
            || $k === Node::KIND_INCDEC || $k === Node::KIND_CAST || $k === Node::KIND_INSTANCEOF
            || $k === Node::KIND_ISSET || $k === Node::KIND_ARRAY_LIT || $k === Node::KIND_NEW_OBJ;
    }

    /** The param a value expression reads, as "<param>|<0|1 via element>", or
     *  null when it reads none. @param array<string,string> $origin */
    private function originOf(Node $n, array $origin): ?string
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL) {
            return $origin[$n->name] ?? null;
        }
        if ($n->kind === Node::KIND_ARRAY_ACCESS) {
            $o = $this->originOf($n->array, $origin);
            if ($o === null) { return null; }
            $parts = \explode('|', $o);
            return $parts[0] . '|1';
        }
        // A value COMPUTED from the param is no element of it: `$a['q'] =
        // count($a)` stores an int into `array &$a`, and counting it as a move
        // left the caller's string buffer holding a raw int (a SIGSEGV).
        if ($this->makesNewValue($n->kind)) { return null; }
        foreach (Walk::children($n) as $c) {
            $o = $this->originOf($c, $origin);
            if ($o !== null) { return $o; }
        }
        return null;
    }

    /**
     * @param array<string,int> $refs the by-ref params asked about, name → index
     * @param array<string,string> $origin {@see elemOrigins}
     * @param array<string,int> $paramIdx
     * @param array<string,bool> $paramVariadic
     * @param array<string,bool> $out {@see extractForeignTokenFacts}
     */
    private function collectForeignTokens(
        Node $n,
        array $refs,
        array $origin,
        array $paramIdx,
        array $paramVariadic,
        array &$out,
        bool $deep = true,
    ): void {
        if ($n->kind === Node::KIND_STORE_LOCAL && isset($refs[$n->name])) {
            // A WHOLE-array write-back (`$input = $out;`, the shape every rebuild
            // takes — array_splice). Judge it by the assigned TYPE, not by origin:
            // the rebuild buffer is filled from the param AND from elsewhere, so
            // it counts as param-derived even where it is not. An element kind
            // equal to the caller's is a no-op here, so a pure move-buffer
            // write-back still costs nothing.
            $at = $n->value->type;
            if ($at->isArray() && $at->element !== null) {
                $ak = $at->element->kind;
                if ($ak !== Type::KIND_UNKNOWN && $ak !== Type::KIND_VOID) {
                    $out['T|' . (string)$refs[$n->name] . '|k:' . $ak] = true;
                }
            }
        } elseif ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_LOAD_LOCAL && isset($refs[$se->array->name])) {
                $pname = $se->array->name;
                $o = $this->originOf($se->value, $origin);
                if ($o === null) {
                    $vk = $se->value->type->kind;
                    if ($vk !== Type::KIND_UNKNOWN && $vk !== Type::KIND_VOID) {
                        $out['T|' . (string)$refs[$pname] . '|k:' . $vk] = true;
                    }
                } else {
                    $t = $this->srcToken($o, $pname, $paramIdx, $paramVariadic);
                    if ($t !== null) { $out['T|' . (string)$refs[$pname] . '|' . $t] = true; }
                }
            }
        } elseif ($n instanceof \Compile\Mir\RefAddr_ || $n instanceof \Compile\Mir\RefCell_) {
            // A reference to an element (`$r = &$a[$k]`, `[&$a[$k]]`) promotes the
            // slot to a reference box: the buffer becomes a cell channel, so the
            // caller's array must carry cell elements.
            $src = $n instanceof \Compile\Mir\RefAddr_ ? $n->lvalue : $n->refSource;
            $b = $src;
            $guard = 0;
            while ($b !== null && $b->kind === Node::KIND_ARRAY_ACCESS && $guard < 16) { $b = $b->array; $guard = $guard + 1; }
            if ($src !== null && $src->kind === Node::KIND_ARRAY_ACCESS && $b !== null
                && $b->kind === Node::KIND_LOAD_LOCAL && isset($refs[$b->name])) {
                $out['T|' . (string)$refs[$b->name] . '|k:' . Type::KIND_CELL] = true;
            }
        } elseif ($n->kind === Node::KIND_CALL || $n->kind === Node::KIND_STATIC_CALL
            || $n->kind === Node::KIND_METHOD_CALL || $n->kind === Node::KIND_NEW_OBJ) {
            // A hand-off, to a method or static callee as much as to a function. One without a by-ref param appends
            // nothing: only a skip.
            $base = 0;
            $sib = [];
            $callee = $this->refCallSite($n, $base, $sib);
            if ($callee !== '' && isset($this->refParamFns[$callee])) {
                $i = $base - 1;
                foreach ($this->refCallArgs($n) as $a) {
                    $i = $i + 1;
                    if ($a->kind !== Node::KIND_LOAD_LOCAL || !isset($refs[$a->name])) { continue; }
                    $h = 'H|' . (string)$refs[$a->name] . '|' . $callee . '#' . (string)$i;
                    foreach ($sib as $arg) {
                        $o = $this->originOf($arg, $origin);
                        if ($o !== null) {
                            $h .= '|' . ($this->srcToken($o, $a->name, $paramIdx, $paramVariadic) ?? 'm');
                            continue;
                        }
                        $at = $arg->type;
                        $h .= '|k:' . $at->kind . ':' . ($at->isArray() && $at->element !== null ? $at->element->kind : $at->kind);
                    }
                    $out[$h] = true;
                }
            }
        }
        if ($deep) { foreach (Walk::children($n) as $c) {
            $this->collectForeignTokens($c, $refs, $origin, $paramIdx, $paramVariadic, $out);
        } }
    }

    /** A param-sourced append token, or null when the source IS the by-ref array
     *  itself (a move, never a widening).
     *  @param array<string,int> $paramIdx @param array<string,bool> $paramVariadic */
    private function srcToken(string $origin, string $pname, array $paramIdx, array $paramVariadic): ?string
    {
        $parts = \explode('|', $origin);
        $src = $parts[0];
        if ($src === $pname) { return null; }
        if (!isset($paramIdx[$src])) { return null; }
        $lead = ($paramVariadic[$src] ?? false) ? 'v:' : 'p:';
        return $lead . (string)$paramIdx[$src] . ':' . $parts[1];
    }

    /**
     * Call sites passing a plain local as the by-ref arg of a foreign-appending
     * param. The local needs widening only when an appended kind has no room in
     * its element type — an already-cell element boxes correctly, and an UNKNOWN
     * one is erased (a different root cause, {@see scanLocalElemFromStores}).
     *
     * @param array<string, array<string,bool>> $foreign
     * @param array<string, bool|Type> $out {@see extractByRefSinkFacts}
     */
    private function collectByRefSinks(Node $n, array $foreign, array &$out, bool $deep = true): void
    {
        if ($n->kind === Node::KIND_CALL || $n->kind === Node::KIND_STATIC_CALL
            || $n->kind === Node::KIND_METHOD_CALL || $n->kind === Node::KIND_NEW_OBJ) {
            $base = 0;
            $sib = [];
            $callee = $this->refCallSite($n, $base, $sib);
            if ($callee !== '') {
                $i = $base - 1;
                foreach ($this->refCallArgs($n) as $a) {
                    $i = $i + 1;
                    $this->byRefSink($callee . '#' . (string)$i, $a, $sib, $foreign, $out);
                }
            }
        } elseif ($n->kind === Node::KIND_INVOKE) {
            // `$f($x)` on a closure whose type names it is a by-ref call like
            // any other; its own params sit after its captures.
            $cname = $this->invokedClosureName($n);
            if ($cname !== '') {
                $iv = $n;
                $caps = $this->closureNodeByName[$cname]->captures;
                $base = \count($caps);
                // A token's index counts the captures first, as the params do.
                $sib = \array_merge($caps, $iv->args);
                $i = -1;
                foreach ($iv->args as $a) {
                    $i = $i + 1;
                    $this->byRefSink($cname . '#' . (string)($base + $i), $a, $sib, $foreign, $out);
                }
            }
        } elseif ($n->kind === Node::KIND_CLOSURE) {
            // `use (&$x)` is a by-ref writer just as much as a by-ref argument
            // is, and the body runs wherever the closure is later invoked —
            // including inside a stdlib function, where nothing local can see
            // the store. Captures are lowered as the LEADING params of
            // `__closure_N` ({@see LowerFns}), so capture index == param index.
            $cl = $n;
            $i = -1;
            foreach ($cl->captures as $cap) {
                $i = $i + 1;
                if (!($cl->captureByRef[$i] ?? false)) { continue; }
                $key = '__closure_' . (string)$cl->id . '#' . (string)$i;
                $this->byRefSink($key, $cap, $cl->captures, $foreign, $out);
            }
        }
        if ($deep) { foreach (Walk::children($n) as $ch) {
            $this->collectByRefSinks($ch, $foreign, $out);
        } }
    }

    /**
     * One by-ref sink — a call argument or a closure capture — as a fact of {@see extractByRefSinkFacts}. Shared so
     * the two carriers cannot drift.
     *
     * @param Node[] $siblings the other args/captures, for param-sourced tokens
     * @param array<string, array<string,bool>> $foreign
     * @param array<string, bool|Type> $out
     */
    private function byRefSink(string $key, Node $a, array $siblings, array $foreign, array &$out): void
    {
        if (!isset($foreign[$key])) { return; }
        if ($a->kind !== Node::KIND_LOAD_LOCAL) { return; }
        if (!$a->type->isArray() || $a->type->element === null) { return; }
        $ek = \count($out) . '|' . $key . '|' . $a->name;
        foreach ($siblings as $s) {
            $st = $s->type;
            $ek .= '|' . $st->kind . ':' . ($st->isArray() && $st->element !== null ? $st->element->kind : $st->kind)
                . ':' . ($st->kind === Type::KIND_UNKNOWN || ($st->isArray() && $st->element !== null && $st->element->kind === Type::KIND_UNKNOWN)
                    ? ($this->hasSpreadChild($s) ? 's' : '') : '');
        }
        $out[$ek] = $a->type;
    }

    /**
     * One sink fact against what its callee is known to append.
     *
     * @param string[] $f the fact's fields: ordinal, `callee#idx`, local, then one descriptor per callee param
     * @param array<string, array<string,bool>> $foreign
     * @param array<string,bool> $found
     * @param array<string,Type> $adopt
     */
    private function widenIfForeign(array $f, Type $t, array $foreign, array &$found, array &$adopt): void
    {
        $key = $f[1];
        $name = $f[2];
        // A specialized clone's parameter is fixed (Monomorphize re-points calls by the generic's name only): when
        // it takes typed elements, widening the caller's array would hand it a representation it was not specialized for, which
        // the next inference run (NarrowReturns' full one, the native backend's) applies — boxed elements read raw
        if (\str_contains($key, '$mono$')) {
            $cut = (int)\strrpos($key, '#');
            $pt = ($this->fnByName[\substr($key, 0, $cut)] ?? null)?->params[(int)\substr($key, $cut + 1)]->type ?? null;
            if ($pt !== null && $pt->isArray() && $pt->element !== null && $pt->element->kind !== Type::KIND_CELL && $pt->element->kind !== Type::KIND_UNKNOWN) { return; }
        }
        $el = $t->element;
        if ($el === null) { return; }
        $ek = $el->kind;
        // A param of a concrete element (a docblock `array<string, Type>`: no clone, Monomorphize specializes only
        // erased params) is the buffer the callee writes, each store converted to that element: a caller array of the
        // same element already speaks it. Widened, it went through a typed copy into the call and a cell copy out of
        // it, per call — `callArgElemsAt(…, $observed, …)` storing a `?Type` into its `array<string, Type>` param
        $cut = \strrpos($key, '#');
        $pt = $cut === false ? null : (($this->fnByName[\substr($key, 0, $cut)] ?? null)?->params[(int)\substr($key, $cut + 1)]->type ?? null);
        if ($pt !== null && $pt->isArray() && !$pt->hasShape() && $pt->element !== null && $pt->element->kind !== Type::KIND_CELL
            && $pt->element->kind !== Type::KIND_UNKNOWN) {
            if ($pt->element->exactString() === $el->exactString()) { return; }
            // a `$x = []` local (erased element) takes the param's type instead ({@see scanByRefElemWiden})
            if ($ek === Type::KIND_UNKNOWN) {
                if (!isset($adopt[$name])) { $adopt[$name] = $pt; }
                return;
            }
        }
        // A CELL element boxes anything — nothing to widen.
        if ($ek === Type::KIND_CELL) { return; }
        // An ERASED element used to be skipped here, deferring to
        // scanLocalElemFromStores. That deferral is unsound for exactly this
        // shape: that scan is INTRA-procedural and reads the local's own stores,
        // so a writer sitting inside a by-ref callee — or inside a closure body
        // the stdlib invokes — is invisible to it. `$out = []; collect($out);`
        // therefore stayed vec[unknown], the callee wrote its string RAW, and
        // the caller decoded the slot as erased and printed a denormal float.
        // The accumulator idiom, which symfony's event dispatcher, config merge
        // and DI passes are built out of.
        //
        // `vec[unknown]` is only ever safe while local refinement can see every
        // writer; a by-ref sink is precisely when it cannot.
        $erased = $ek === Type::KIND_UNKNOWN;
        $sibs = \count($f) - 3;
        foreach ($foreign[$key] as $tok => $unused) {
            if (\str_starts_with($tok, 'k:')) {
                // For an erased element the kind never matches, so this widens —
                // which is the point.
                if (\substr($tok, 2) !== $ek) { $found[$name] = true; }
                continue;
            }
            // A param-sourced append is judged from what THIS site passed at
            // that index — which is why `sort()`-family moves stay off the
            // widening path and a matching kind costs nothing.
            $parts = \explode(':', $tok);
            $j = (int)$parts[1];
            $flag = $parts[2];
            $last = \str_starts_with($tok, 'v:') ? $sibs - 1 : $j;
            for ($k = $j; $k <= $last; $k = $k + 1) {
                if ($k >= $sibs) {
                    // The index is not AT this site. A closure's own declared
                    // params sit past its captures and are supplied by whoever
                    // invokes it, so `function ($v, $k) use (&$out) { $out[] =
                    // "$k=$v"; }` handed to array_walk_recursive appends a value
                    // of provenance nothing here can see. An erased element
                    // cannot absorb an unknown raw value; a concrete one keeps
                    // the old benefit of the doubt.
                    if ($erased) { $found[$name] = true; }
                    break;
                }
                $at = \explode(':', $f[$k + 3]);
                $ak = $flag === '1' ? $at[1] : $at[0];
                // A variadic pack built from a spread of an ERASED array feeds
                // elements of unknown kind into a concrete slot: nothing here
                // proves they fit.
                if ($ak === Type::KIND_UNKNOWN && !$erased && $at[2] === 's') {
                    $found[$name] = true;
                    continue;
                }
                if ($ak === Type::KIND_UNKNOWN || $ak === Type::KIND_VOID) { continue; }
                // With an erased element there is no kind to match, so any
                // concrete append widens — `array_push($erased, "x")` wrote its
                // string raw into a buffer the caller then read as erased.
                if ($ak !== $ek) { $found[$name] = true; }
            }
        }
    }

    private function hasSpreadChild(Node $n): bool
    {
        foreach (Walk::children($n) as $c) {
            if ($c->kind === Node::KIND_SPREAD) { return true; }
        }
        return false;
    }

    /** A `vec[vec[scalar]]` — element is a concrete inner array whose own leaf is
     *  a concrete value kind (int/float/string/bool). Such a nested array reads and
     *  writes raw at every level; a nested element write needs no cell demotion. */
    private function isHomogeneousNestedScalarArray(Type $t): bool
    {
        $el = $t->element;
        if ($el === null || !$el->isArray()) { return false; }
        $leaf = $el->element;
        if ($leaf === null) { return false; }
        $k = $leaf->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT
            || $k === Type::KIND_STRING || $k === Type::KIND_BOOL;
    }

    /** @param array<string,bool> $found */
    private function scanLocalElemNode(Node $n, array &$found, bool $deep = true): void
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_LOAD_LOCAL
                && $se->array->type->isArray()
                && $se->array->type->element !== null
                && $se->array->type->element->kind === Type::KIND_UNKNOWN
                && $se->value->type->kind === Type::KIND_CELL) {
                $found[$se->array->name] = true;
            }
            // Nested store `$a[k][...] = v` (any depth): the base is a chain of
            // ArrayAccess rooted at a local, so that local holds ARRAYS
            // (containers) — its element is a cell. Without this the local's
            // element stays UNKNOWN and the nested write-back stores the inner
            // array ptr RAW ({@see EmitLlvmBuiltins::vecWriteBack}) while var_dump
            // reads it back as a cell → garbage float. `$a[k][j]=v` auto-vivifies
            // `$a[k]=[]`.
            if ($se->array->kind === Node::KIND_ARRAY_ACCESS) {
                $root = $se->array->array;
                while ($root->kind === Node::KIND_ARRAY_ACCESS) { $root = $root->array; }
                // A HOMOGENEOUS nested array of a concrete scalar (`vec[vec[float]]`)
                // needs no cell demotion: every element is itself an inner array
                // (raw ptr) and every leaf a concrete scalar, so nested reads/writes,
                // var_dump AND a bare-`array` callee all agree on the raw repr.
                // Demoting it to vec[cell] boxes the inner arrays, which then fault
                // when passed to a bare-array param that reads elements raw (a
                // repr-conflict Monomorphize can't see). Only a heterogeneous or
                // auto-vivified (`[]` → unknown-element) container needs the cell.
                if ($root->kind === Node::KIND_LOAD_LOCAL && $root->type->isArray()
                    && !$this->isHomogeneousNestedScalarArray($root->type)) {
                    $found[$root->name] = true;
                }
            }
        }
        if ($deep) { foreach (Walk::children($n) as $c) { $this->scanLocalElemNode($c, $found); } }
    }

    /**
     * ONE traversal for the three SHAPE facts that used to take three: which
     * locals are assoc / record / mixed-element containers, which are `++`'d
     * strings, and which are float slots.
     *
     * They fuse because they are independent — disjoint output sets, and none
     * reads another's. What they are NOT independent of is {@see
     * InferTypes::$localTypes}: `isStringKey` consults it, so this scan has to
     * stay on the same side of the seeding loops in {@see
     * InferNodes::inferFunctionOnce} that it is on today. That is also why the
     * arith-used / by-ref-pinned group ({@see scanLocalFacts}) is a SECOND walk
     * and not part of this one.
     *
     * Profiling: 43 of 43 callers of `Walk::children` were `InferTypes`, and the
     * seven whole-body scans allocated 9.5 MB of child arrays EACH on the 1/4
     * manifest — the same tree, once per predicate.
     *
     * @param array<string,bool> $incTargets IncDec-target local names
     * @param array<string,bool> $strAssigned locals assigned a string-producing value;
     *        the INTERSECTION with $incTargets is a string local that gets `++`'d
     *        (see {@see inferIncDec})
     */
    private function scanLocalShapes(Node $n, array &$incTargets, array &$strAssigned): void
    {
        $k = $n->kind;

        // ── `++` on a string local ───────────────────────────────────────
        if ($k === Node::KIND_INCDEC) {
            if ($n->op === '+') { $incTargets[$n->name] = true; }
        } elseif ($k === Node::KIND_STORE_LOCAL) {
            $vk = $n->value->kind;
            if ($vk === Node::KIND_STRING_CONST || $vk === Node::KIND_CONCAT) {
                $strAssigned[$n->name] = true;
            }
        }

        // ── float slots ──────────────────────────────────────────────────
        if ($k === Node::KIND_STORE_LOCAL) {
            $sl = $n;
            // Only a SELF-REFERENTIAL float store (`$s = $s + 1.5`, i.e. a `+=`
            // compound) makes a float slot — the loop-accumulator shape. A plain
            // `$x = 2.5` in one if/else branch must stay an int|float numeric
            // CELL (handled by cellMergeLocals), NOT be forced to float; forcing
            // it would make the int branch read float (`g(true)` -> float(9)).
            // A bare `$v = (float)$v` is a conversion, not an accumulator: the
            // int the slot held before it (on a path that skips it) stays an int.
            $vk = $sl->value->kind;
            $arith = $vk === Node::KIND_ADD || $vk === Node::KIND_SUB || $vk === Node::KIND_MUL
                || $vk === Node::KIND_DIV || $vk === Node::KIND_NEG;
            if ($arith && $this->valueIsFloatProducing($sl->value)
                && $this->valueReadsLocal($sl->value, $sl->name)) {
                $this->floatLocals[$sl->name] = true;
            }
        }

        // ── container shape ──────────────────────────────────────────────
        $this->scanAssocNode($n);

        foreach (Walk::children($n) as $c) {
            $this->scanLocalShapes($c, $incTargets, $strAssigned);
        }
    }

    /** The per-node half of the container-shape scan — see {@see scanLocalShapes}. */
    private function scanAssocNode(Node $n): void
    {
        if ($n->kind === Node::KIND_REF_ALIAS) {
            $this->aliasTargets[] = $n->target;
            $this->aliasSources[] = $n->source;
            return;
        }
        if ($n->kind === Node::KIND_FOREACH) {
            $fe = $n;
            if ($fe->byRef && $fe->array->kind === Node::KIND_LOAD_LOCAL) { $this->byRefFeBind[$fe->valueVar] = $fe->array->name; }
        }
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_LOAD_LOCAL) {
                $name = $se->array->name;
                $this->recordDisqualified[$name] = true; // element-mutated → not a record
                if ($se->index->kind !== Node::KIND_NULL_CONST) {
                    if ($se->index->type->kind === Type::KIND_CELL) {                    // Dynamic int-or-string key (a tagged cell, e.g. an erased
                        // foreach key) → cell-keyed assoc, not a vec.
                        $this->assocLocals[$name] = true;
                        $this->cellKeyLocals[$name] = true;
                    } elseif ($this->isStringKey($se->index)) {
                        $this->assocLocals[$name] = true;
                        // A LITERAL string key (`$m["a"]=…`) — paired with a literal
                        // int key below it makes a mixed-key array (cell key). Only
                        // literals qualify: a variable int/string key is the
                        // generic dynamic case (handled by the CELL-key branch) and
                        // must not force every string-keyed map to a cell key.
                        if ($se->index->kind === Node::KIND_STRING_CONST) {
                            $this->strLitKeyLocals[$name] = true;
                        }
                    } elseif ($se->index->kind === Node::KIND_INT_CONST) {
                        $this->intKeyLocals[$name] = true;
                    }
                }
                // Track the coarse value KIND of every element store (any key,
                // incl. append) so a heterogeneous array seeds a CELL element.
                $cls = $this->coarseValueClass($se->value);
                if ($cls !== '') {
                    if (!isset($this->assocValClasses[$name])) { $this->assocValClasses[$name] = []; }
                    $this->assocValClasses[$name][$cls] = true;
                }
                // `$a[k] = []` — an empty inner array value (infers vec[unknown]).
                if ($se->value->kind === Node::KIND_ARRAY_LIT
                    && \count($se->value->elements) === 0) {
                    $this->emptyArrValLocals[$name] = true;
                }
            } elseif ($se->array->kind === Node::KIND_ARRAY_ACCESS) {
                // A nested store `$a[k][…] = v` where the value is a scalar: mark
                // the OUTER base local so an empty inner `[]` promotes to vec[cell].
                $top = $se->array;
                $base = $se->array->array;
                // Any depth: `$a[k1][k2][…] = v` mutates the root just as `$a[k][…]` does.
                while ($base->kind === Node::KIND_ARRAY_ACCESS) { $top = $base; $base = $base->array; }
                if ($base->kind === Node::KIND_LOAD_LOCAL) {
                    $bname = $base->name;
                    $this->recordDisqualified[$bname] = true; // nested mutation
                    // The key on the root vivifies an element of the root: `$g[$w][] = $i` with a
                    // string `$w` makes `$g` string-keyed as surely as `$g[$w] = []` does.
                    if ($top->index->type->kind === Type::KIND_CELL) {
                        $this->assocLocals[$bname] = true;
                        $this->cellKeyLocals[$bname] = true;
                    } elseif ($this->isStringKey($top->index)) {
                        $this->assocLocals[$bname] = true;
                    }
                    $cls = $this->coarseValueClass($se->value);
                    if ($cls === 'int' || $cls === 'float' || $cls === 'string' || $cls === 'bool' || $cls === 'null') {
                        $this->nestedScalarStoreLocals[$bname] = true;
                    }
                }
            }
        } elseif ($n->kind === Node::KIND_STORE_LOCAL) {
            // `foreach ($a as &$v) { $v = X; }` writes X into $a's element.
            $bsl = $n;
            if (isset($this->byRefFeBind[$bsl->name])) {
                $bcls = $this->coarseValueClass($bsl->value);
                $barr = $this->byRefFeBind[$bsl->name];
                if ($bcls !== '') {
                    if (!isset($this->assocValClasses[$barr])) { $this->assocValClasses[$barr] = []; }
                    $this->assocValClasses[$barr][$bcls] = true;
                }
                $this->recordDisqualified[$barr] = true;
            }
            // Seed the value-class set from an array-LITERAL assignment too, so a
            // later differing store promotes to a cell element: `$r = [1,2]` (num)
            // then `$r[0] = "a"` (string) is a genuinely mixed array — without the
            // literal's `int` the store's lone `string` looks homogeneous and the
            // string is written raw into a vec[int] (read back as garbage bits).
            $sl = $n;
            if ($sl->value->kind === Node::KIND_ARRAY_LIT) {
                $elems = $sl->value->elements;
                $allStr = \count($elems) > 0;
                foreach ($elems as $el) {
                    if ($el->value === null) { continue; }
                    $cls = $this->coarseValueClass($el->value);
                    if ($cls !== '') {
                        if (!isset($this->assocValClasses[$sl->name])) { $this->assocValClasses[$sl->name] = []; }
                        $this->assocValClasses[$sl->name][$cls] = true;
                    }
                    if ($el->key === null || $el->key->kind !== Node::KIND_STRING_CONST) {
                        $allStr = false;
                    }
                }
                // An all-string-literal-key literal is a record candidate; any
                // other literal shape (vec / dynamic keys) disqualifies the local.
                if ($allStr) { $this->recordLitLocals[$sl->name] = true; }
                else { $this->recordDisqualified[$sl->name] = true; }
            } else {
                // Assigned a non-literal value → can't be a static record.
                $this->recordDisqualified[$sl->name] = true;
            }
        }
    }

    /**
     * Mark locals handed to a BY-REF parameter whose declared type is a concrete
     * scalar ({@see InferTypes::$refPinnedLocals}).
     *
     * Such a slot's representation is not the caller's to choose: the callee
     * writes it back as a raw `int` because that is what `int &$pos` says, so
     * promoting the caller's name to a cell leaves the two ends disagreeing —
     * `__mc_sess_take_value(string $s, int &$pos)` advanced the cursor and the
     * decode loop then read the raw word as a tagged one, so every value after
     * the first came back NULL / float(0).
     */
    private function scanRefPinnedNode(Node $n, string $k): void
    {
        if ($k !== Node::KIND_CALL) { return; }
        $callee = $this->fnByName[$n->function] ?? null;
        if ($callee === null) { return; }
        foreach ($n->args as $i => $a) {
            $p = $callee->params[$i] ?? null;
            if ($p === null || !$p->byRef) { continue; }
            if (!$this->isScalarReprKind($p->type)) { continue; }
            $this->markRefPinnedLocal($a);
        }
    }

    /**
     * A TYPED by-ref param whose word is rewritten as another kind (`function
     * f(string &$c) { $c = 7; }`): php's reference is not typed past the entry
     * coercion, so the caller's variable becomes that kind. The callee wrote
     * the raw int into the caller's string slot (SIGSEGV on the next read).
     * The param becomes a cell — the callee's stores box, and the callers'
     * slots follow it through {@see scanRefCellArgWiden}, the `mixed &` rule.
     *
     * "Rewritten" is any path the WORD can be rewritten through
     * ({@see refWordForeign}): a whole store of another kind (a cell or union
     * value too — `$i = strpos(...)` leaves `false`), a hand-off to a by-ref
     * param of another representation (symfony/yaml forwards `int &$i` down to
     * the body that stores `false`), a `use (&$i)` closure whose body does
     * either. The driver iterates this with {@see scanRefCellArgWiden} to a
     * fixpoint, so a retype travels up a forwarding chain one hop per round.
     * A null into a pointer-shaped param is that param's own null.
     *
     * One call site reaches every override through the same slot, so the
     * override FAMILY of a retyped method agrees on the cell — an override that
     * kept the raw scalar would read the caller's cell word as an int. The
     * family is the methods of that name whose classes share a supertype
     * declaring it, not every method of that name.
     */
    private function scanByRefParamRetype(Module $module): bool
    {
        /** @var array<int, array<string, bool>> $factsByFn */
        $factsByFn = [];
        /** @var array<string, array<string, bool>> $factsByName the body `fnByName` answers with */
        $factsByName = [];
        foreach ($module->functions as $i => $fn) {
            $facts = $this->extractRefWordFacts($fn);
            if ($facts === []) { continue; }
            $factsByFn[$i] = $facts;
            if (($this->fnByName[$fn->name] ?? null) === $fn) { $factsByName[$fn->name] = $facts; }
        }
        return $this->reduceByRefParamRetype($module, $factsByFn, $factsByName);
    }

    /**
     * What a body does to the word of each by-ref param `idx` (a closure's by-ref captures are such params):
     *   `B|idx`             rebinds it to another slot (`$p = &$a[$k]`, `$p = &$o->q`);
     *   `R|idx`             stores a reference to it (`[&$p]`, `$o->q = &$p`): the param rides a cell so the callee can
     *                       share ONE box;
     *   `K|idx|kind`        stores a value of that known kind into it, whole;
     *   `H|idx|pos|callee`  hands it (or `&$p`) to param `pos` of a resolved callee;
     *   `C|idx|closure|i`   a closure captures it by reference as its param `i`.
     * @return array<string, bool>
     */
    private function extractRefWordFacts(FunctionDef $fn): array
    {
        $facts = [];
        /** @var array<string, int> $refs */
        $refs = [];
        $idx = 0;
        foreach ($fn->params as $p) {
            if ($p->byRef && !$p->variadic) { $refs[$p->name] = $idx; }
            $idx = $idx + 1;
        }
        if ($refs === []) { return $facts; }
        $this->collectRefWordFacts($fn->body, $refs, false, false, $facts);
        return $facts;
    }

    /**
     * `$inCell`: under a stored reference, whose own operand is all it stores. `$inClosure`: under a closure literal,
     * another frame — only its captures share the word.
     * @param array<string, int> $refs
     * @param array<string, bool> $out
     */
    private function collectRefWordFacts(Node $n, array $refs, bool $inCell, bool $inClosure, array &$out): void
    {
        $kids = Walk::children($n);
        if ($n->kind === Node::KIND_REF_ADDR && $n instanceof \Compile\Mir\RefAddr_ && isset($refs[$n->target])) {
            $out['B|' . (string)$refs[$n->target]] = true;
        }
        if ($n->kind === Node::KIND_REF_CELL) {
            if (!$inCell && $kids[0]->kind === Node::KIND_LOAD_LOCAL && isset($refs[$kids[0]->name])) {
                $out['R|' . (string)$refs[$kids[0]->name]] = true;
            }
            $inCell = true;
        }
        if (!$inClosure) {
            if ($n->kind === Node::KIND_STORE_LOCAL && isset($refs[$n->name])) {
                $vk = $n->value->type->kind;
                if ($vk !== Type::KIND_UNKNOWN && $vk !== Type::KIND_VOID) { $out['K|' . (string)$refs[$n->name] . '|' . $vk] = true; }
            }
            if ($n->kind === Node::KIND_CLOSURE) {
                $cls = $n->type->class ?? '';
                $i = -1;
                foreach ($n->captures as $c) {
                    $i = $i + 1;
                    if (!($n->captureByRef[$i] ?? false) || $cls === '') { continue; }
                    if ($c->kind !== Node::KIND_LOAD_LOCAL || !isset($refs[$c->name])) { continue; }
                    $out['C|' . (string)$refs[$c->name] . '|' . $cls . '|' . (string)$i] = true;
                }
                $inClosure = true;
            } else {
                $offset = 0;
                $fname = $this->refCalleeOf($n, $offset);
                if ($fname !== '' && isset($this->fnByName[$fname])) {
                    foreach ($this->refCallArgs($n) as $i => $a) {
                        $an = '';
                        if ($a->kind === Node::KIND_LOAD_LOCAL) { $an = $a->name; }
                        elseif ($a->kind === Node::KIND_REF_ADDR) { $an = $a->target; }
                        if ($an === '' || !isset($refs[$an])) { continue; }
                        $out['H|' . (string)$refs[$an] . '|' . (string)($offset + $i) . '|' . $fname] = true;
                    }
                }
            }
        }
        foreach ($kids as $c) { $this->collectRefWordFacts($c, $refs, $inCell, $inClosure, $out); }
    }

    /**
     * {@see refWordForeign} over the facts of {@see extractRefWordFacts}: can by-ref param `$idx` of `$fname` (declared
     * kind `$kind`) be rewritten as a word of ANOTHER kind? The callee params are read live, so a param this scan
     * already retyped counts.
     * @param array<string, array<string, bool>> $factsByName
     * @param array<string, bool> $facts the body under question
     */
    private function refWordForeignFacts(array $factsByName, array $facts, int $idx, string $kind, int $depth): bool
    {
        foreach ($facts as $ek => $unused) {
            $parts = \explode('|', $ek);
            if ((int)$parts[1] !== $idx) { continue; }
            if ($parts[0] === 'K') {
                $vk = $parts[2];
                $ownNull = $vk === Type::KIND_NULL && ($kind === Type::KIND_STRING || $kind === Type::KIND_OBJ);
                if ($vk !== $kind && !$ownNull) { return true; }
            } elseif ($parts[0] === 'H') {
                $callee = $this->fnByName[$parts[3]] ?? null;
                $p = $callee === null ? null : ($callee->params[(int)$parts[2]] ?? null);
                if ($p === null || !$p->byRef) { continue; }
                $pk = $p->type->kind;
                if ($pk !== Type::KIND_UNKNOWN && $pk !== $kind) { return true; }
            } elseif ($parts[0] === 'C') {
                if ($depth >= 4 || !isset($this->fnByName[$parts[2]])) { continue; }
                if ($this->refWordForeignFacts($factsByName, $factsByName[$parts[2]] ?? [], (int)$parts[3], $kind, $depth + 1)) { return true; }
            }
        }
        return false;
    }

    /**
     * @param array<string, array<string, bool>> $factsByName
     * @param array<string, bool> $facts of `$fn`
     */
    private function paramWordForeign(array $factsByName, array $facts, FunctionDef $fn, int $idx, string $kind): bool
    {
        $r = $this->refWordForeignFacts($factsByName, $facts, $idx, $kind, 0);
        if ($this->scanVerifyOn() && $r !== $this->refWordForeign($fn->body, $fn->params[$idx]->name, $kind, 0)) {
            throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: scanByRefParamRetype facts differ from the walk in '
                . $fn->name . '/$' . $fn->params[$idx]->name);
        }
        return $r;
    }

    /**
     * @param array<int, array<string, bool>> $factsByFn by position in `$module->functions`
     * @param array<string, array<string, bool>> $factsByName
     */
    private function reduceByRefParamRetype(Module $module, array $factsByFn, array $factsByName): bool
    {
        $changed = false;
        /** @var array<string, string> $methodOf fn name → method name */
        $methodOf = [];
        foreach ($this->classes as $cn => $cd) {
            foreach ($cd->methodNames as $mm => $unused) {
                $fk = $cn . '__' . $mm;
                if (isset($this->fnByName[$fk])) { $methodOf[$fk] = $mm; }
            }
        }
        /** @var array<string, bool> $retyped "fn#idx" of every method param widened here */
        $retyped = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isPrelude || $fn->isExtern) { continue; }
            $idx = -1;
            $caps = $module->closureCaptures[$fn->name] ?? 0;
            $facts = $factsByFn[$i] ?? [];
            foreach ($fn->params as $p) {
                $idx = $idx + 1;
                if (!$p->byRef || $p->variadic) { continue; }
                // A GENERATOR's by-ref param outlives the call: its body runs after the
                // caller's write-back of a representation-converting scratch slot, so the
                // lazy write landed in the scratch (#187). The cell is the repr every
                // caller's slot can share by address. A capture binds an address already.
                if ($fn->isGenerator && $idx >= $caps && $p->type->kind !== Type::KIND_CELL) {
                    $this->retypeByRefParamCell($fn, $p);
                    $changed = true;
                    continue;
                }
                // An ARRAY or scalar param the body rebinds (`$array = &$array[$k]`) names slots of two
                // representations — the caller's raw array, then an element cell — and the
                // emitter types the local once, so the first access wrote a boxed word into
                // the caller's variable. The cell carries both.
                if (($p->type->isArray() || $this->isByRefRetypeKind($p->type)) && isset($facts['B|' . (string)$idx])) {
                    $this->retypeByRefParamCell($fn, $p);
                    $changed = true;
                    continue;
                }
                if (!$this->isByRefStoredRetypeKind($p->type)) { continue; }
                // An array has two reasons: the body keeps a reference to it, and the
                // holder shares the caller's box; or the body rewrites its word with another
                // kind, a hand-off to a cell by-ref param included (symfony's DeepClone
                // forwards `array &$refs` to an untyped `&$refs`). A capture binds an address already.
                if (!$this->isByRefRetypeKind($p->type) && ($idx < $caps
                    || (!($p->refKept)
                        && !isset($facts['R|' . (string)$idx])
                        && !($p->type->isArray() && $this->paramWordForeign($factsByName, $facts, $fn, $idx, Type::KIND_ARRAY))))) { continue; }
                // A param the body keeps a reference to is handed the caller's REF cell (a
                // property slot retyped by scanRefCellProps): a raw scalar param would be fed a
                // scratch copy written back only on a normal return.
                if (!($p->refKept)
                    && !$this->paramWordForeign($factsByName, $facts, $fn, $idx, $p->type->kind)
                    && !isset($facts['R|' . (string)$idx])) { continue; }
                $this->retypeByRefParamCell($fn, $p);
                $changed = true;
                if (isset($methodOf[$fn->name])) { $retyped[$fn->name . '#' . (string)$idx] = true; }
            }
        }
        if (\count($retyped) === 0) { return $changed; }
        foreach ($module->functions as $fn) {
            if ($fn->isExtern || !isset($methodOf[$fn->name])) { continue; }
            $m = $methodOf[$fn->name];
            $idx = -1;
            foreach ($fn->params as $p) {
                $idx = $idx + 1;
                if (!$p->byRef || $p->variadic || !$this->isByRefStoredRetypeKind($p->type)) { continue; }
                foreach ($retyped as $rk => $unused) {
                    $cut = \strrpos($rk, '#');
                    if ($cut === false || \substr($rk, $cut + 1) !== (string)$idx) { continue; }
                    $rf = \substr($rk, 0, $cut);
                    // By name, whatever the classes: an erased receiver dispatches to unrelated
                    // holders too, and they all read the one address the site hands over.
                    if (($methodOf[$rf] ?? '') !== $m) { continue; }
                    $this->retypeByRefParamCell($fn, $p);
                    $changed = true;
                    break;
                }
            }
        }
        return $changed;
    }

    private function isByRefRetypeKind(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL
            || $k === Type::KIND_STRING || ($k === Type::KIND_OBJ && !isset($this->enums[$t->class ?? '']));
    }

    /** {@see isByRefRetypeKind}, plus an array (a bare `array` is KIND_UNKNOWN): a stored reference shares the caller's box. */
    private function isByRefStoredRetypeKind(Type $t): bool
    {
        return $t->isArray() || $t->kind === Type::KIND_UNKNOWN || $this->isByRefRetypeKind($t);
    }

    private function retypeByRefParamCell(FunctionDef $fn, \Compile\Mir\Param $p): void
    {
        $p->type = Type::cell();
        $p->retypedByRef = true;
        $this->byRefCaptureCellLocals[$fn->name][$p->name] = true;
        $this->rescanTargets[$fn->name] = true;
        if (\Compile\Stats::$on) { \Compile\Stats::bump('infer.byref.retype', 1); }
    }

    /**
     * Can the by-ref word `$name` (declared kind `$kind`) be rewritten under
     * `$n` as a word of ANOTHER kind? A whole store of another kind; a hand-off
     * (`$name` or `&$name`) to a by-ref param of a resolvable callee declared
     * otherwise (a cell, an erased `&$v`, another scalar); a `use (&$name)`
     * closure whose body does either to its capture. Depth-bounded through
     * nested closures.
     */
    private function refWordForeign(Node $n, string $name, string $kind, int $depth): bool
    {
        if ($n->kind === Node::KIND_STORE_LOCAL && $n->name === $name) {
            $vt = $n->value->type;
            $vk = $vt->kind;
            $ownNull = $vk === Type::KIND_NULL && ($kind === Type::KIND_STRING || $kind === Type::KIND_OBJ);
            if ($vk !== Type::KIND_UNKNOWN && $vk !== Type::KIND_VOID && $vk !== $kind && !$ownNull) { return true; }
        }
        if ($n->kind === Node::KIND_CLOSURE) {
            if ($depth >= 4) { return false; }
            $cls = $n->type->class ?? '';
            $cf = $cls !== '' ? ($this->fnByName[$cls] ?? null) : null;
            $i = -1;
            foreach ($n->captures as $c) {
                $i = $i + 1;
                if (!($n->captureByRef[$i] ?? false) || $cf === null) { continue; }
                if ($c->kind !== Node::KIND_LOAD_LOCAL || $c->name !== $name) { continue; }
                $pn = $this->paramNameAt($cf, $i);
                if ($pn !== '' && $this->refWordForeign($cf->body, $pn, $kind, $depth + 1)) { return true; }
            }
            // The closure's own body is a different frame: only its captures
            // (above) share this word.
            return false;
        }
        $offset = 0;
        $fname = $this->refCalleeOf($n, $offset);
        $callee = $fname !== '' ? ($this->fnByName[$fname] ?? null) : null;
        if ($callee !== null) {
            foreach ($this->refCallArgs($n) as $i => $a) {
                $an = '';
                if ($a->kind === Node::KIND_LOAD_LOCAL) { $an = $a->name; }
                elseif ($a->kind === Node::KIND_REF_ADDR) { $an = $a->target; }
                if ($an !== $name) { continue; }
                $p = $callee->params[$offset + $i] ?? null;
                if ($p === null || !$p->byRef) { continue; }
                $pk = $p->type->kind;
                if ($pk !== Type::KIND_UNKNOWN && $pk !== $kind) { return true; }
            }
        }
        foreach (Walk::children($n) as $c) {
            if ($this->refWordForeign($c, $name, $kind, $depth)) { return true; }
        }
        return false;
    }

    /** Does any method `$cls` has (declared or inherited) take param `$pi` by
     *  reference as a cell? */
    private function anyMethodTakesCellRef(string $cls, int $pi): bool
    {
        $c = $cls;
        $seen = [];
        while ($c !== '' && !isset($seen[$c])) {
            $seen[$c] = true;
            $cd = $this->classes[$c] ?? null;
            if ($cd === null) { return false; }
            foreach ($cd->methodNames as $mm => $unused) {
                $fn = $this->fnByName[$c . '__' . $mm] ?? null;
                $p = $fn === null ? null : ($fn->params[$pi] ?? null);
                if ($p !== null && $p->byRef && $p->type->kind === Type::KIND_CELL) { return true; }
            }
            $c = $cd->parent;
        }
        return false;
    }

    /** A body that answers `$method` on a receiver typed `$cls` when `$cls`
     *  itself declares none — an interface, or an abstract declaration: the
     *  first override among its descendants, the one the emitter takes the
     *  call's signature from. */
    private function overrideBody(string $cls, string $method): ?FunctionDef
    {
        $key = $cls . '::' . $method;
        $name = $this->overrideBodyMemo[$key] ?? null;
        if ($name === null) {
            $name = '';
            foreach ($this->classes as $cn => $cd) {
                if ($cn === $cls || !isset($cd->methodNames[$method])) { continue; }
                if (!isset($this->fnByName[$cn . '__' . $method])) { continue; }
                if ($this->classImplementsT($cn, $cls)) { $name = $cn . '__' . $method; break; }
            }
            $this->overrideBodyMemo[$key] = $name;
        }
        return $name === '' ? null : ($this->fnByName[$name] ?? null);
    }

    /**
     * A by-value param a conditional `=&` (or by-ref foreach) rebinds to a target of another representation
     * reads in one representation on both paths: its slot is a cell, the arriving value boxed at entry.
     *
     * @param array<string, bool> $names
     */
    private function collectReboundRawParams(FunctionDef $fn, array &$names): void
    {
        if (\count($fn->params) === 0 || !($this->bodyHas($fn, Node::KIND_REF_ADDR)
            || $this->bodyHas($fn, Node::KIND_REF_BIND) || $this->bodyHas($fn, Node::KIND_FOREACH))) {
            return;
        }
        /** @var array<string, Type> $bound */
        $bound = [];
        \Compile\Mir\LocalSlots::boundRefTypes($fn->body, $bound);
        foreach ($fn->params as $p) {
            $bt = $bound[$p->name] ?? null;
            if ($bt === null || $bt->kind === $p->type->kind || !$this->paramArrivesRaw($fn, $p->name)) { continue; }
            $names[$p->name] = true;
        }
    }

    /**
     * A local handed to a BY-REF parameter declared CELL (`mixed &$v`) is one
     * word the callee may rewrite as ANY kind — `retype($a)` turns an int into a
     * string — so the caller's slot has to be a cell for that name, exactly as a
     * by-ref CAPTURE shared with a closure is ({@see scanByRefCaptureWiden}; the
     * same table, the same store-side retype). Without it the call boxed the
     * raw local into a scratch cell and unboxed the result BY THE CALLER'S OLD
     * TYPE: `$a = 5; retype($a)` read the string pointer back as an int.
     * docs/design/value-channels.md, P5.
     *
     * A concrete-scalar by-ref param is the OPPOSITE pin ({@see scanRefPinnedNode});
     * an erased (`&$v`, no hint) one is left alone — its callee writes raw words
     * by its own static types, and widening every such caller is a repr change
     * this scan does not make.
     */
    private function scanRefCellArgWiden(Module $module): bool
    {
        $this->indexRefParamFns();
        /** @var array<int, array<string, bool>> $factsByFn */
        $factsByFn = [];
        foreach ($module->functions as $i => $fn) {
            if ($fn->isPrelude) { continue; }
            // An imported body lives in a dependency's `.o`, not ours to retype.
            if ($fn->isExtern) { continue; }
            $factsByFn[$i] = $this->extractRefArgSites($fn);
        }
        return $this->reduceRefCellArgWiden($module, $factsByFn);
    }

    /** @var array<string, bool> functions with a by-ref param: what the by-ref extractors skip call sites by */
    private array $refParamFns = [];

    private function indexRefParamFns(): void
    {
        $this->refParamFns = [];
        foreach ($this->fnByName as $name => $fn) {
            foreach ($fn->params as $p) {
                if ($p->byRef) { $this->refParamFns[$name] = true; break; }
            }
        }
    }

    /**
     * `site|offset|callee` for each call site that may hand a slot over by reference: its index in the body's `callsite`
     * list ({@see bodyNodesOf}), then what {@see refCalleeOf} resolves ('' = `$o->$m(…)`, any method of the class). A callee
     * without a by-ref param is skipped, a builtin kept only where {@see refCellArgAt} has a rule for it.
     * @return array<string, bool>
     */
    private function extractRefArgSites(FunctionDef $fn): array
    {
        $facts = [];
        $i = -1;
        foreach ($this->bodyNodesOf($fn, 'callsite') as $n) {
            $i = $i + 1;
            $offset = 0;
            $fname = $this->refCalleeOf($n, $offset);
            if ($fname === '') {
                if ($n->kind !== Node::KIND_INVOKE || $n->callee->kind !== Node::KIND_DYN_PROP) { continue; }
            } elseif (!isset($this->refParamFns[$fname])) {
                if ($n->kind !== Node::KIND_CALL) { continue; }
                if ($fname !== 'array_walk' && $fname !== 'array_walk_recursive'
                    && (isset($this->fnByName[$fname]) || !\Compile\Mir\VecCopyOnAssign::mutatesArg0($fname))) { continue; }
            }
            $facts[(string)$i . '|' . (string)$offset . '|' . $fname] = true;
        }
        return $facts;
    }

    /**
     * Judges each site against its callee's params, then widens. The site NODES are read here, not in the extractor: a
     * by-ref param this loop retyped ({@see retypeByRefParamElems}) and a static whose nodes it retyped
     * ({@see widenStaticPropElem}) are seen by the functions after it, and {@see markByRefPropTypeError} writes the node.
     * @param array<int, array<string, bool>> $factsByFn in module order
     */
    private function reduceRefCellArgWiden(Module $module, array $factsByFn): bool
    {
        $changed = false;
        foreach ($module->functions as $i => $fn) {
            $facts = $factsByFn[$i] ?? [];
            if ($fn->isPrelude || $fn->isExtern) { continue; }
            // Needs no call site, so it is asked before the empty-facts skip.
            $rebound = [];
            $this->collectReboundRawParams($fn, $rebound);
            if ($facts === [] && $rebound === [] && !$this->scanVerifyOn()) { continue; }
            $names = [];
            $elems = [];
            $props = [];
            $statics = [];
            $sites = $this->bodyNodesOf($fn, 'callsite');
            foreach ($facts as $ek => $unused) {
                $parts = \explode('|', $ek);
                $this->refCellArgAt($sites[(int)$parts[0]], $parts[2], (int)$parts[1], $names, $elems, $props, $statics);
            }
            foreach ($facts as $ek => $unused) {
                $parts = \explode('|', $ek);
                $this->mixedRefPointerAt($fn->body, $sites[(int)$parts[0]], $parts[2], (int)$parts[1], $names);
            }
            if ($this->scanVerifyOn()) {
                $vNames = [];
                $vElems = [];
                $vProps = [];
                $vStatics = [];
                $this->scanRefCellArgNode($fn->body, $vNames, $vElems, $vProps, $vStatics);
                $this->scanMixedRefPointerLocals($fn->body, $fn->body, $vNames);
                $bad = self::scanSetDiff('names', $vNames, $names) . self::scanSetDiff('elems', $vElems, $elems)
                    . self::scanSetDiff('props', $vProps, $props) . self::scanSetDiff('statics', $vStatics, $statics);
                if ($bad !== '') {
                    throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: scanRefCellArgWiden replay differs from the walk in '
                        . $fn->name . ':' . $bad);
                }
            }
            foreach ($rebound as $local => $unused) { $names[$local] = true; }
            foreach ($names as $local => $unused) {
                if (!isset($this->byRefCaptureCellLocals[$fn->name][$local])) {
                    $this->byRefCaptureCellLocals[$fn->name][$local] = true;
                    $this->boxParamAtEntry($fn, $local);
                    $this->rescanTargets[$fn->name] = true;
                    $changed = true;
                }
            }
            foreach ($elems as $local => $unused) {
                // A by-value param converts at entry ({@see
                // InferNodes::cellElemParamEntry}). A BY-REF one is the caller's
                // buffer: the param itself becomes a cell-element array and its
                // callers' arrays follow it (the sink below, next round).
                $this->retypeByRefParamElems($fn, $local);
                if (isset($this->byRefCellElemLocals[$fn->name][$local])) { continue; }
                $this->byRefCellElemLocals[$fn->name][$local] = true;
                $this->rescanTargets[$fn->name] = true;
                $changed = true;
            }
            foreach ($props as $key => $unused) {
                if ($this->widenPropElemToCell($key)) { $changed = true; }
            }
            foreach ($statics as $g => $unused) {
                if ($this->widenStaticPropElem($module, $g)) { $changed = true; }
            }
        }
        return $changed;
    }

    /**
     * A STATIC array property whose element is handed to a cell by-ref param:
     * its slot is one global cell, so the declared literal default and every
     * node reading it have to agree on cell elements. The default is built at
     * lowering from the slot's declared type and InferTypes never sees it — the
     * literal is retyped here, with every `StaticProp_` of that cell.
     */
    private function widenStaticPropElem(Module $module, string $global): bool
    {
        $di = -1;
        $n = \count($module->globalNames);
        for ($i = 0; $i < $n; $i = $i + 1) {
            if ($module->globalNames[$i] === $global) { $di = $i; break; }
        }
        if ($di < 0) { return false; }
        $def = $module->globalDefaults[$di];
        if ($def->kind !== Node::KIND_ARRAY_LIT || !$def->type->isArray()) { return false; }
        if (($def->type->element->kind ?? '') === Type::KIND_CELL) { return false; }
        $nt = $def->type->key !== null ? Type::assoc($def->type->key, Type::cell()) : Type::vec(Type::cell());
        $def->type = $nt;
        foreach ($module->functions as $fn) {
            if (!$this->bodyHas($fn, Node::KIND_STATIC_PROP)) { continue; }
            if ($this->retypeStaticPropCell($fn->body, $global, $nt)) { $this->rescanTargets[$fn->name] = true; }
        }
        return true;
    }

    private function retypeStaticPropCell(Node $n, string $global, Type $nt): bool
    {
        $hit = false;
        if ($n->kind === Node::KIND_STATIC_PROP && $n->global === $global && $n->type->isArray()) { $n->type = $nt; $hit = true; }
        foreach (Walk::children($n) as $c) {
            if ($this->retypeStaticPropCell($c, $global, $nt)) { $hit = true; }
        }
        return $hit;
    }

    /** A by-ref array param `$name` of `$fn` → a cell-element array, recorded so
     *  its callers widen ({@see Module::$inferByRefElemRetyped}). */
    private function retypeByRefParamElems(FunctionDef $fn, string $name): void
    {
        $idx = -1;
        foreach ($fn->params as $p) {
            $idx = $idx + 1;
            if ($p->name !== $name) { continue; }
            if (!$p->byRef || $p->variadic) { return; }
            $pt = $p->type;
            if (!$pt->isArray() || $pt->isShape() || $pt->element === null) { return; }
            if ($pt->element->kind === Type::KIND_CELL) { return; }
            $p->type = $pt->isAssoc() && $pt->key !== null ? Type::assoc($pt->key, Type::cell()) : Type::vec(Type::cell());
            $this->byRefElemRetyped[$fn->name . '#' . (string)$idx] = true;
            return;
        }
    }

    /**
     * May this body retype local `$name`'s element channel to a cell? A local
     * bound to a literal it builds itself, or a value-capture copy, converts at
     * its store; a param only per {@see widenElemParam} (which, for a by-ref
     * one, retypes it — so ask only when about to widen).
     *
     * @param array<string,bool> $params
     * @param array<string,bool> $lits
     */
    private function ownsElemRepr(FunctionDef $fn, string $name, array $params, array $lits): bool
    {
        if (isset($params[$name])) { return $this->widenElemParam($fn, $name); }
        return isset($lits[$name]) || $this->isValueCaptureCopy($fn, $name);
    }

    /**
     * May a widening of param `$name`'s element channel to a cell be made from
     * the body? Only where the caller's representation is CONVERTED: a by-value
     * param is rebuilt with boxed elements at entry ({@see
     * InferNodes::cellElemParamEntry}); a by-ref one is retyped and its callers'
     * arrays follow ({@see retypeByRefParamElems}) — never a shared prelude body's.
     */
    private function widenElemParam(FunctionDef $fn, string $name): bool
    {
        $i = -1;
        foreach ($fn->params as $p) {
            $i = $i + 1;
            if ($p->name !== $name) { continue; }
            if ($p->variadic || !$this->isTypedElemArray($this->paramArrivalType($fn, $i))) { return false; }
            if ($p->byRef) {
                // (an adapter keeps the element a native library was compiled for: the callee it names is cloned for it)
                if ($fn->isPrelude || \Compile\Native\NativeLib::declared($fn->name)) { return false; }
                $this->retypeByRefParamElems($fn, $name);
            }
            return true;
        }
        return false;
    }

    /**
     * The type param `$i` ARRIVES in: its declared type, except a by-value
     * closure capture that declares nothing — the uniform closure ABI erases it,
     * and the body is seeded with the capture site's type instead.
     */
    private function paramArrivalType(FunctionDef $fn, int $i): Type
    {
        $p = $fn->params[$i];
        if ($p->type->kind !== Type::KIND_UNKNOWN || $p->byRef) { return $p->type; }
        $cl = $this->closureNodeByName[$fn->name] ?? null;
        if ($cl === null || !isset($cl->captures[$i]) || ($cl->captureByRef[$i] ?? false)) { return $p->type; }
        return $cl->captures[$i]->type;
    }

    private function hasConvertibleElemBinding(FunctionDef $fn): bool
    {
        if (\str_starts_with($fn->name, '__closure_')) { return true; }
        foreach ($fn->params as $p) {
            if (!$p->variadic && $this->isTypedElemArray($p->type)) { return true; }
        }
        return false;
    }

    /** A closure's `use ($name)` copy: bound once, by a store from its capture
     *  param `__cap_<name>`, so that store converts it like a param's entry. */
    private function isValueCaptureCopy(FunctionDef $fn, string $name): bool
    {
        return $this->valueCaptureIndex($fn, $name) >= 0;
    }

    /** The {@see typeValueClass} of the elements a `use ($name)` copy arrives
     *  with — the capture SITE's array, which the body's own nodes may not
     *  have been typed from yet. '' when unknown or not such a copy. */
    private function valueCaptureElemClass(FunctionDef $fn, string $name): string
    {
        $i = $this->valueCaptureIndex($fn, $name);
        if ($i < 0) { return ''; }
        $cl = $this->closureNodeByName[$fn->name] ?? null;
        if ($cl === null || !isset($cl->captures[$i])) { return ''; }
        $t = $cl->captures[$i]->type;
        if (!$this->isTypedElemArray($t)) { return ''; }
        return $this->typeValueClass($t->element);
    }

    private function valueCaptureIndex(FunctionDef $fn, string $name): int
    {
        if (!\str_starts_with($fn->name, '__closure_')) { return -1; }
        $i = -1;
        foreach ($fn->params as $p) {
            $i = $i + 1;
            if ($p->name === '__cap_' . $name) { return $p->byRef ? -1 : $i; }
        }
        return -1;
    }

    /** An unshaped array of raw elements that a store into a cell-element slot
     *  rebuilds ({@see \Compile\Mir\Ownership::forwardCellifies}). */
    private function isTypedElemArray(Type $t): bool
    {
        return \Compile\Mir\Ownership::forwardCellifies(Type::vec(Type::cell()), $t);
    }

    /** `Class::prop` → its array element channel becomes a cell; true when it changed. */
    private function widenPropElemToCell(string $key): bool
    {
        $cut = \strpos($key, '::');
        if ($cut === false || $cut < 0) { return false; }
        $cd = $this->classes[\substr($key, 0, $cut)] ?? null;
        if ($cd === null) { return false; }
        $prop = \substr($key, $cut + 2, \strlen($key) - $cut - 2);
        $cur = $cd->propertyTypes[$prop] ?? null;
        if ($cur === null || !$cur->isArray() || $cur->isShape()) { return false; }
        if (($cur->element->kind ?? '') === Type::KIND_CELL) { return false; }
        return $this->setPropType($cd, $prop, ($cur->key !== null && $cur->isAssoc())
            ? Type::assoc($cur->key, Type::cell())
            : Type::vec(Type::cell()));
    }

    /**
     * The callee's mangled name for a call node of any kind, with the index of
     * its first declared param among the callee's params (a method or ctor
     * carries `$this` in slot 0, a closure its captures first); '' when the
     * target is not statically known.
     */
    private function refCalleeOf(Node $n, int &$offset): string
    {
        $offset = 0;
        if ($n->kind === Node::KIND_CALL) { return $n->function; }
        if ($n->kind === Node::KIND_INVOKE) {
            $cname = $this->invokedClosureName($n);
            if ($cname !== '') { $offset = \count($this->closureNodeByName[$cname]->captures); }
            return $cname;
        }
        if ($n->kind === Node::KIND_METHOD_CALL) {
            $mc = $n;
            $recv = $mc->object->type->class ?? '';
            if ($recv === '') {
                // An erased receiver (`Class|false` lowers to a plain cell): the first declarer of the method NAME stands for the callee, as the emitter and VivifyRefArgs do.
                $only = $this->anyDeclarerFn($mc->method);
                if ($only === '') { return ''; }
                $offset = 1;
                return $only;
            }
            $decl = $this->resolveMethodClass($recv, $mc->method);
            $offset = 1;
            if ($decl !== '' && isset($this->fnByName[$decl . '__' . $mc->method])) { return $decl . '__' . $mc->method; }
            // An interface or abstract declaration has no body: the call binds
            // by the override the emitter takes its signature from.
            $ob = $this->overrideBody($recv, $mc->method);
            if ($ob !== null) { return $ob->name; }
            $offset = 0;
            return '';
        }
        if ($n->kind === Node::KIND_STATIC_CALL) {
            // A selfish instance call prepends `$this` at lowering, so the
            // static form indexes from 0 like a free call.
            $sc = $n;
            $decl = $this->resolveMethodClass($sc->class, $sc->method);
            return $decl === '' ? '' : $decl . '__' . $sc->method;
        }
        if ($n->kind === Node::KIND_NEW_OBJ) {
            $no = $n;
            $decl = $this->resolveMethodClass($no->class, '__construct');
            if ($decl === '') { return ''; }
            $offset = 1;
            return $decl . '____construct';
        }
        return '';
    }

    /** @var array<string,string> */
    private array $anyDeclarerMemo = [];
    private bool $anyDeclarerBuilt = false;

    /** The first function declaring `$method`: the rule {@see VivifyRefArgs} vivifies by, so both agree on an erased receiver. */
    private function anyDeclarerFn(string $method): string
    {
        if (!$this->anyDeclarerBuilt) {
            // One pass: the first function (in table order) per method name — what
            // VivifyRefArgs::firstDeclarer finds, without walking every name per method.
            $this->anyDeclarerBuilt = true;
            $this->anyDeclarerMemo = [];
            foreach ($this->fnByName as $fname => $_) {
                $i = \strpos((string)$fname, '__');
                if ($i === false) { continue; }
                $m = \substr((string)$fname, $i + 2);
                if (!isset($this->anyDeclarerMemo[$m])) { $this->anyDeclarerMemo[$m] = (string)$fname; }
            }
        }
        return $this->anyDeclarerMemo[$method] ?? '';
    }

    /**
     * A function, static, method or constructor call as by-ref sinks: the
     * callee ('' when unknown), the param index of its first argument, and
     * `$sib` index-aligned with the callee's params (the receiver — or for a
     * constructor the new object — in slot 0), as `p:<idx>` tokens count them.
     *
     * @param Node[] $sib
     */
    private function refCallSite(Node $n, int &$base, array &$sib): string
    {
        $callee = $this->refCalleeOf($n, $base);
        $sib = $this->refCallArgs($n);
        if ($base === 1) {
            if ($n->kind === Node::KIND_METHOD_CALL) { $mc = $n; \array_unshift($sib, $mc->object); }
            else { \array_unshift($sib, $n); }
        }
        return $callee;
    }

    /** The arguments of a call node of any kind. @return Node[] */
    private function refCallArgs(Node $n): array
    {
        if ($n->kind === Node::KIND_CALL) { return $n->args; }
        if ($n->kind === Node::KIND_INVOKE) { $iv = $n; return $iv->args; }
        if ($n->kind === Node::KIND_METHOD_CALL) { $mc = $n; return $mc->args; }
        if ($n->kind === Node::KIND_STATIC_CALL) { $sc = $n; return $sc->args; }
        if ($n->kind === Node::KIND_NEW_OBJ) { $no = $n; return $no->args; }
        return [];
    }

    /**
     * @param array<string,bool> $names locals whose slot must be a cell
     * @param array<string,bool> $elems locals whose ELEMENT channel must be a cell
     * @param array<string,bool> $props `Class::prop` whose element channel must be a cell
     * @param array<string,bool> $statics globals whose slot must be a cell
     */
    private function scanRefCellArgNode(Node $n, array &$names, array &$elems, array &$props, array &$statics): void
    {
        $offset = 0;
        $fname = $this->refCalleeOf($n, $offset);
        $this->refCellArgAt($n, $fname, $offset, $names, $elems, $props, $statics);
        foreach (Walk::children($n) as $c) {
            $this->scanRefCellArgNode($c, $names, $elems, $props, $statics);
        }
    }

    /**
     * The per-node step of {@see scanRefCellArgNode}, replayed over the sites of {@see extractRefArgSites}; `$fname` and
     * `$offset` are what {@see refCalleeOf} answers for `$n`.
     * @param array<string,bool> $names
     * @param array<string,bool> $elems
     * @param array<string,bool> $props
     * @param array<string,bool> $statics
     */
    private function refCellArgAt(Node $n, string $fname, int $offset, array &$names, array &$elems, array &$props, array &$statics): void
    {
        if ($fname !== '') {
            // Every call kind through one resolver: a method, static, nullsafe
            // (a ternary over a method call) or `new` argument is the same
            // shared word as a free call's.
            $callee = $this->fnByName[$fname] ?? null;
            if ($callee !== null) {
                foreach ($this->refCallArgs($n) as $i => $a) {
                    $p = $callee->params[$offset + $i] ?? null;
                    if ($p === null || !$p->byRef) { continue; }
                    if ($a->kind === Node::KIND_PROPERTY_ACCESS) {
                        $this->markByRefPropTypeError($n, $fname, $p, $a, $i + 1);
                    }
                    // Only while the param IS still that array: a later retype to a whole
                    // cell (a generator's by-ref param) shares the caller's SLOT instead,
                    // which the slot sink below widens.
                    if (isset($this->byRefElemRetyped[$fname . '#' . (string)($offset + $i)]) && $p->type->isArray()) {
                        // The callee's by-ref array became a cell-element one;
                        // the argument's buffer is that same buffer.
                        $this->refArrayArgSink($a, $elems, $props, $statics);
                        continue;
                    }
                    // An in-out array the callee REASSIGNS whole
                    // (`array_splice`: `$input = $out`) and is handed a `mixed`
                    // value of another kind (`$replacement`) comes back holding
                    // that kind too, so the caller's array holds cells.
                    if ($a->kind === Node::KIND_LOAD_LOCAL && $a->type->isArray()
                        && ($a->type->element->kind ?? Type::KIND_CELL) !== Type::KIND_CELL
                        && ($p->type->kind === Type::KIND_UNKNOWN || $p->type->isArray())) {
                        $whole = [];
                        $this->collectWholeStores($callee->body, $whole);
                        if (isset($whole[$p->name])
                            && $this->mixedArgForeignTo($callee, $offset, $n, $a->type->element->kind)) {
                            $elems[$a->name] = true;
                            continue;
                        }
                    }
                    $this->erasedElemRefRoot($a, $elems, $props, $statics);
                    $this->refArgSlotSink($p, $a, $names, $elems, $props, $statics);
                }
            } elseif ($n->kind === Node::KIND_CALL && $n->args !== [] && \Compile\Mir\VecCopyOnAssign::mutatesArg0($fname)) {
                // a builtin's in-out array (`array_unshift($this->a[$k], $v)`): the element is handed by reference too
                $this->erasedElemRefRoot($n->args[0], $elems, $props, $statics);
            }
        } elseif ($n->kind === Node::KIND_INVOKE && $n->callee->kind === Node::KIND_DYN_PROP) {
            // `$o->$m($x)`: the name is a runtime value, so any method of the
            // receiver's class may bind the slot — one taking it as a cell
            // makes the caller's slot a cell.
            $cls = $n->callee->object->type->class ?? '';
            if ($cls !== '') {
                foreach ($n->args as $i => $a) {
                    $an = '';
                    if ($a->kind === Node::KIND_LOAD_LOCAL) { $an = $a->name; }
                    elseif ($a->kind === Node::KIND_REF_ADDR) { $an = $a->target; }
                    if ($an === '' || isset($names[$an])) { continue; }
                    if ($this->anyMethodTakesCellRef($cls, $i + 1)) { $names[$an] = true; }
                }
            }
        }
        // `array_walk($xs, function (int &$v) { $v = 'other kind'; })`: the
        // callback rewrites each element of the walked array, so its buffer
        // holds cells.
        if ($n->kind === Node::KIND_CALL && ($n->function === 'array_walk' || $n->function === 'array_walk_recursive')
            && \count($n->args) >= 2 && $n->args[1]->kind === Node::KIND_CLOSURE && $n->args[0]->type->isArray()) {
            $cn = $n->args[1]->type->class ?? '';
            $cf = $cn !== '' ? ($this->fnByName[$cn] ?? null) : null;
            $cp = $cf === null ? null : ($cf->params[\count($n->args[1]->captures)] ?? null);
            $ek = $n->args[0]->type->element->kind ?? Type::KIND_UNKNOWN;
            if ($cp !== null && $cp->byRef && $this->isCoercibleScalarKind($ek)
                && ($cp->retypedByRef || $this->refWordForeign($cf->body, $cp->name, $ek, 0))) {
                $this->refArrayArgSink($n->args[0], $elems, $props, $statics);
            }
        }
    }

    /**
     * A local handed BY REF to an object/string param (`?Tg &$o`) that the same
     * function also gives ANOTHER pointer kind — `foreach (['a'] as $k)` then
     * `$k = null; parse($p, $k)`. One slot cannot hold both representations, and
     * the flow-narrowed `null` at the call site hides the string slot from
     * {@see refArgSlotSink}: the callee wrote an object into a string slot.
     *
     * @param array<string,bool> $names
     */
    private function scanMixedRefPointerLocals(Node $body, Node $n, array &$names): void
    {
        $offset = 0;
        $fname = $this->refCalleeOf($n, $offset);
        $this->mixedRefPointerAt($body, $n, $fname, $offset, $names);
        foreach (Walk::children($n) as $c) {
            $this->scanMixedRefPointerLocals($body, $c, $names);
        }
    }

    /** The per-node step of {@see scanMixedRefPointerLocals}, replayed like {@see refCellArgAt}.
     *  @param array<string,bool> $names */
    private function mixedRefPointerAt(Node $body, Node $n, string $fname, int $offset, array &$names): void
    {
        $callee = $fname !== '' ? ($this->fnByName[$fname] ?? null) : null;
        if ($callee !== null) {
            foreach ($this->refCallArgs($n) as $i => $a) {
                $p = $callee->params[$offset + $i] ?? null;
                if ($p === null || !$p->byRef) { continue; }
                $pk = $p->type->kind;
                if ($pk !== Type::KIND_OBJ && $pk !== Type::KIND_STRING) { continue; }
                $an = '';
                if ($a->kind === Node::KIND_LOAD_LOCAL) { $an = $a->name; }
                elseif ($a->kind === Node::KIND_REF_ADDR) { $an = $a->target; }
                if ($an === '' || isset($names[$an])) { continue; }
                if ($this->localHoldsOtherPointer($body, $an, $pk)) { $names[$an] = true; }
            }
        }
    }

    /** Is `$name` stored (or foreach-bound) as a pointer kind other than `$pk`? */
    private function localHoldsOtherPointer(Node $n, string $name, string $pk): bool
    {
        $k = '';
        if ($n->kind === Node::KIND_STORE_LOCAL && $n->name === $name) {
            $k = $n->value->type->kind;
        } elseif ($n->kind === Node::KIND_FOREACH && $n->valueVar === $name && !$n->byRef) {
            $k = $n->array->type->element->kind ?? '';
        }
        if ($k === Type::KIND_OBJ || $k === Type::KIND_STRING || $k === Type::KIND_ARRAY) {
            if ($k !== $pk) { return true; }
        }
        foreach (Walk::children($n) as $c) {
            if ($this->localHoldsOtherPointer($c, $name, $pk)) { return true; }
        }
        return false;
    }

    /**
     * A TYPED property handed by reference to a param of ANOTHER scalar type:
     * php refuses the binding — the coercion the param asks for would change
     * the type of a reference the property's type also constrains — with
     * `f(): Argument #1 ($x) must be of type string, int given, called in …`.
     * We coerced silently. The message is fixed here; the value's
     * `get_debug_type` is the one runtime part ({@see
     * EmitLlvmCalls::byRefAddrOf} throws it before taking the address).
     */
    private function markByRefPropTypeError(Node $call, string $fname, \Compile\Mir\Param $p, Node $a, int $argNo): void
    {
        $pa = $a;
        $pa->byRefTypeErrorHead = '';
        $pa->byRefTypeErrorTail = '';
        $pk = $p->type->kind;
        if (!$this->isCoercibleScalarKind($pk)) { return; }
        $cls = $pa->object->type->class ?? null;
        if ($cls === null || $cls === '') { return; }
        $cd = $this->classes[$cls] ?? null;
        if ($cd === null) { return; }
        $pm = $cd->propertyMeta[$pa->property] ?? null;
        if ($pm === null) { return; }
        $hint = \strtolower(\ltrim($pm->typeHint, '?'));
        $tk = $hint === 'int' ? Type::KIND_INT : ($hint === 'float' ? Type::KIND_FLOAT
            : ($hint === 'bool' ? Type::KIND_BOOL : ($hint === 'string' ? Type::KIND_STRING : '')));
        if ($tk === '' || $tk === $pk) { return; }
        $display = $this->byRefCalleeDisplay($call, $fname);
        if ($display === '') { return; }
        $expected = $pk === Type::KIND_INT ? 'int' : ($pk === Type::KIND_FLOAT ? 'float'
            : ($pk === Type::KIND_BOOL ? 'bool' : 'string'));
        $pa->byRefTypeErrorHead = $display . '(): Argument #' . (string)$argNo . ' ($' . $p->name
            . ') must be of type ' . $expected . ', ';
        $tail = ' given';
        if ($call->line > 0 && $this->moduleSourceFile !== '') {
            $tail = $tail . ', called in ' . $this->moduleSourceFile . ' on line ' . (string)$call->line;
        }
        $pa->byRefTypeErrorTail = $tail;
    }

    /** The name php prints for the callee of a by-ref binding error: `f`,
     *  `C::m`, `C::__construct`; '' for a closure (php spells those by file
     *  and line, which the binding error is not worth guessing). */
    private function byRefCalleeDisplay(Node $call, string $fname): string
    {
        if ($call->kind === Node::KIND_CALL) { return $fname; }
        if ($call->kind === Node::KIND_INVOKE) { return ''; }
        // `Class__method`, the method's own name possibly `__`-led
        // (`C____construct`): the FIRST separator ends the class.
        $cut = \strpos($fname, '__');
        if ($cut === false || $cut <= 0) { return ''; }
        return \substr($fname, 0, $cut) . '::' . \substr($fname, $cut + 2);
    }

    /** A whole array argument whose buffer must hold cells: a local's (or a
     *  by-value param's, or — transitively — a by-ref param's) element
     *  channel, or a property's.
     * @param array<string,bool> $elems
     * @param array<string,bool> $props
     * @param array<string,bool> $statics
     */
    private function refArrayArgSink(Node $a, array &$elems, array &$props, array &$statics): void
    {
        $t = $a->type;
        if (!$t->isArray() || $t->element === null || $t->element->kind === Type::KIND_CELL) { return; }
        if ($a->kind === Node::KIND_LOAD_LOCAL) {
            $elems[$a->name] = true;
        } elseif ($a->kind === Node::KIND_PROPERTY_ACCESS) {
            $pa = $a;
            $cls = $pa->object->type->class ?? null;
            if ($cls !== null && $cls !== '') { $props[$cls . '::' . $pa->property] = true; }
        } elseif ($a->kind === Node::KIND_STATIC_PROP) {
            $statics[$a->global] = true;
        }
    }

    /** Does a call pass a `mixed` (cell) parameter an array or scalar whose element/own kind is not `$kind`? */
    private function mixedArgForeignTo(\Compile\Mir\FunctionDef $callee, int $offset, Node $call, string $kind): bool
    {
        foreach ($this->refCallArgs($call) as $i => $arg) {
            $q = $callee->params[$offset + $i] ?? null;
            if ($q === null || $q->byRef || $q->type->kind !== Type::KIND_CELL) { continue; }
            $ak = $arg->type->isArray() ? ($arg->type->element->kind ?? Type::KIND_CELL) : $arg->type->kind;
            if ($ak !== $kind) { return true; }
        }
        return false;
    }

    /**
     * One by-ref argument against its param. A CELL param may leave any kind
     * in the slot. A TYPED scalar/string param handed a DIFFERENT concrete
     * kind converts the caller's variable on entry (php coerces `int` to
     * "12" for `string &$x`), so the caller's slot holds the param's kind
     * afterwards: the callee read the raw int as a string pointer. Both make
     * the slot — or, for an element, its buffer (a local's, a by-value
     * param's, a property's) — a cell; the call then takes the cell scratch,
     * which decodes by the param's type. A typed PROPERTY itself is a typed
     * reference in php: the scratch writes back through the property's own
     * type, which is that coercion, so it needs nothing here.
     *
     * @param array<string,bool> $names
     * @param array<string,bool> $elems
     * @param array<string,bool> $props
     * @param array<string,bool> $statics
     */
    private function refArgSlotSink(\Compile\Mir\Param $p, Node $a, array &$names, array &$elems, array &$props, array &$statics): void
    {
        $pk = $p->type->kind;
        $ak = $a->type->kind;
        if ($pk === Type::KIND_CELL) {
            if ($a->kind === Node::KIND_LOAD_LOCAL) {
                $names[$a->name] = true;
                return;
            }
            if ($a->kind === Node::KIND_REF_ADDR && $a->target !== '') {
                $names[$a->target] = true;
                return;
            }
            if ($a->kind !== Node::KIND_ARRAY_ACCESS || !$this->isCoercibleScalarKind($ak)) { return; }
        } else {
            if (!$this->isCoercibleScalarKind($pk)) { return; }
            if ($ak === $pk && !$p->refOut && $a->kind === Node::KIND_ARRAY_ACCESS && $a->array->kind === Node::KIND_LOAD_LOCAL) {
                // `inc($m[3])` over `int &$n`: a missing key is vivified as null before php's TypeError for it, so the
                // array must be able to hold that null (#839). ponytail: locals only; a present key is not proven.
                $elems[$a->array->name] = true;
                return;
            }
            if (!$this->isCoercibleScalarKind($ak) || $ak === $pk) { return; }
            if ($a->kind === Node::KIND_LOAD_LOCAL) {
                $names[$a->name] = true;
                return;
            }
        }
        if ($a->kind !== Node::KIND_ARRAY_ACCESS) { return; }
        $aa = $a;
        $base = $aa->array;
        if ($base->kind === Node::KIND_LOAD_LOCAL) {
            $elems[$base->name] = true;
        } elseif ($base->kind === Node::KIND_PROPERTY_ACCESS) {
            $pa = $base;
            $cls = $pa->object->type->class ?? null;
            if ($cls !== null && $cls !== '') { $props[$cls . '::' . $pa->property] = true; }
        } elseif ($base->kind === Node::KIND_STATIC_PROP) {
            $statics[$base->global] = true;
        }
    }

    /**
     * An element handed by reference whose array erases its element (`vec[unknown]`, `assoc[string, unknown]`, at any
     * level of the access chain): the element becomes a reference box, so the root array's channel is a cell (refs-m6
     * decision 6: the front end promotes every array an element reference is taken of; a raw channel holds no REF).
     *
     * @param array<string,bool> $elems
     * @param array<string,bool> $props
     * @param array<string,bool> $statics
     */
    private function erasedElemRefRoot(Node $a, array &$elems, array &$props, array &$statics): void
    {
        $erased = false;
        $b = $a;
        $guard = 0;
        while ($b->kind === Node::KIND_ARRAY_ACCESS && $guard < 16) {
            $b = $b->array;
            $guard = $guard + 1;
            if ($b->type->isArray() && !$b->type->isShape() && ($b->type->element->kind ?? Type::KIND_UNKNOWN) === Type::KIND_UNKNOWN) { $erased = true; }
        }
        if (!$erased || !$b->type->isArray() || ($b->type->element->kind ?? '') === Type::KIND_CELL) { return; }
        if ($b->kind === Node::KIND_LOAD_LOCAL) {
            $elems[$b->name] = true;
        } elseif ($b->kind === Node::KIND_PROPERTY_ACCESS) {
            $cls = $b->object->type->class ?? null;
            if ($cls !== null && $cls !== '') { $props[$cls . '::' . $b->property] = true; }
        } elseif ($b->kind === Node::KIND_STATIC_PROP) {
            $statics[$b->global] = true;
        }
    }

    private function isCoercibleScalarKind(string $k): bool
    {
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT
            || $k === Type::KIND_BOOL || $k === Type::KIND_STRING;
    }

    /** Mark locals used as an ARITHMETIC operand ({@see InferTypes::$arithUsedLocals}) —
     *  the signal that a null-seeded, UNKNOWN-bodied loop accumulator is NUMERIC
     *  (must carry a tag) rather than an object handle (rides raw as ptr 0). */
    private function scanArithUsedNode(Node $n, string $k): void
    {
        if ($k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL
            || $k === Node::KIND_DIV || $k === Node::KIND_MOD) {
            $this->markArithLocal($n->left);
            $this->markArithLocal($n->right);
        } elseif ($k === Node::KIND_NEG) {
            $this->markArithLocal($n->operand);
        }
    }

    /**
     * Mark arrays this function builds from `[]` and nothing else
     * ({@see InferTypes::$localBuiltArrays}).
     *
     * The gate on {@see InferTypes::$elemLoopLocals}, and the reason that
     * promotion is sound: such an array holds only what element stores right here
     * put in it, so pinning it to the element type those stores prove cannot
     * contradict a value that is already inside. An array that arrived from
     * anywhere else — a bare-`array` callee return, a by-ref fill, a captured
     * closure variable — may hold NaN-boxed cells, and re-typing it `vec[string]`
     * would read a tag as a pointer.
     *
     * Disqualifiers are deliberately blunt: any non-`[]` whole-value store, any
     * appearance ANYWHERE inside a call's argument list, any reference binding,
     * and any mention inside a closure. Missing a candidate costs precision;
     * admitting a wrong one costs memory safety.
     *
     * ⚠ The argument test walks the whole argument SUBTREE and is not a test for
     * a bare `LoadLocal`. A by-ref argument is a `ref_addr` node wrapping the
     * local, so a shape test on the argument itself misses precisely the case
     * that matters — the callee filling the array. The compiler's own
     * `scanLocalElemFromStores` is that shape (`$found = []` handed to
     * `scanLocalElemNode($body, $found)` which fills it with STRING keys), and it
     * mis-compiled itself one generation later: the array was pinned `vec[bool]`
     * and the key repr check caught it. Two generations, not one — a fix to
     * inference is only proven by the build that USES it.
     */
    private function scanLocalFacts(Node $body): void
    {
        $seed = [];
        $bad = [];
        $read = [];
        $this->elSeen = [];
        $this->elBad = [];
        $this->elEmpty = [];
        $this->walkLocalFacts($body, $seed, $bad, $read, false);
        $out = [];
        foreach ($seed as $name => $unused) {
            if (isset($bad[$name])) { continue; }
            // Must be READ as an element somewhere. An accumulator that is only
            // ever written (`$out[] = $v`, `$out[$k] = $v` — nearly every array
            // in this compiler) can never observe the erased element channel, so
            // pinning it buys nothing and costs everything: without this test the
            // promotion fired 1104 times in ONE source file, committing an element
            // repr on arrays that had deliberately stayed uncommitted, and one of
            // those commits contradicted a by-ref callee's refined parameter.
            // The defect is a READ that precedes the store proving the element;
            // no read, no defect.
            if (!isset($read[$name])) { continue; }
            $out[$name] = true;
        }
        $this->localBuiltArrays = $out;
    }

    /**
     * ONE traversal for the three LATE per-local facts: built-from-`[]`,
     * arith-used, by-ref-pinned. Separate whole-body walks before, and
     * they fuse for the same reason as {@see scanLocalShapes} — disjoint output
     * sets, no scan reading another's, and nothing writes `localTypes` between
     * the call sites they used to occupy.
     *
     * The `$seed` / `$bad` / `$read` by-ref accumulators stay by-ref: `$bad` is
     * handed to {@see markLocalNamesIn}, which takes `array &$out`, and passing
     * a PROPERTY through a by-ref parameter is a different (and much less
     * settled) representation question than passing a local. This signature is
     * the one that already worked.
     *
     * @param array<string,bool> $seed
     * @param array<string,bool> $bad
     * @param array<string,bool> $read
     */
    private function walkLocalFacts(Node $n, array &$seed, array &$bad, array &$read, bool $inClosure): void
    {
        $k = $n->kind;
        $this->scanArithUsedNode($n, $k);
        $this->scanRefPinnedNode($n, $k);
        $this->noteEmptyLitStore($n);
        if ($k === Node::KIND_ARRAY_ACCESS && $n->array->kind === Node::KIND_LOAD_LOCAL) {
            // An element READ of a local. A plain `$out[$k] = v` does NOT reach
            // here — a StoreElement holds its base directly, not wrapped in an
            // ArrayAccess — so this marks exactly the locals whose elements are
            // observed.
            $read[$n->array->name] = true;
        }
        if ($k === Node::KIND_CLOSURE) {
            $inClosure = true;
        } elseif ($inClosure && $k === Node::KIND_LOAD_LOCAL) {
            $bad[$n->name] = true;
        } elseif ($k === Node::KIND_STORE_LOCAL) {
            $v = $n->value;
            if ($v->kind === Node::KIND_ARRAY_LIT && \count($v->elements) === 0) {
                $seed[$n->name] = true;
            } else {
                $bad[$n->name] = true;
            }
        } elseif ($k === Node::KIND_REF_ADDR || $k === Node::KIND_REF_ALIAS
                  || $k === Node::KIND_REF_BIND || $k === Node::KIND_REF_CELL) {
            $this->markLocalNamesIn($n, $bad);
        } elseif ($k === Node::KIND_CALL || $k === Node::KIND_STATIC_CALL
                  || $k === Node::KIND_METHOD_CALL) {
            foreach ($n->args as $a) { $this->markLocalNamesIn($a, $bad); }
        }
        foreach (Walk::children($n) as $c) {
            $this->walkLocalFacts($c, $seed, $bad, $read, $inClosure);
        }
    }

    /**
     * Mark every local NAME read anywhere under `$n`.
     *
     * @param array<string,bool> $out
     */
    private function markLocalNamesIn(Node $n, array &$out): void
    {
        if ($n->kind === Node::KIND_LOAD_LOCAL) { $out[$n->name] = true; }
        foreach (Walk::children($n) as $c) { $this->markLocalNamesIn($c, $out); }
    }
}
