<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\BitOp;
use Compile\Mir\BitNot_;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayElement_;
use Compile\Mir\ArrayLit;
use Compile\Mir\Spread_;
use Compile\Mir\Block;
use Compile\Mir\ClassDef;
use Compile\Mir\EnumDef;
use Compile\Mir\BoolConst;
use Compile\Mir\Break_;
use Compile\Mir\Call;
use Compile\Mir\Walk;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Continue_;
use Compile\Mir\Goto_;
use Compile\Mir\Label_;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
use Compile\Mir\FloatConst;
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
use Compile\Mir\RefAddr_;
use Compile\Mir\Throw_;
use Compile\Mir\Yield_;
use Compile\Mir\TryCatch_;
use Compile\Mir\MirCatch;
use Compile\Mir\Ternary;
use Compile\Mir\Switch_;
use Compile\Mir\SwitchArm_;
use Compile\Mir\Match_;
use Compile\Mir\MatchArm_;
use Compile\Mir\If_;
use Compile\Mir\IntConst;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\NullConst;
use Compile\Mir\Param;
use Compile\Mir\Pass;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\While_;
use Parser\Ast\Program;

/**
 * Class, enum, trait and interface declarations → ClassDef: the layout, the
 * inherited members, the property hooks.
 *
 * A trait on the one {@see LowerFromAst} host — split by concern so a reader opens
 * the file for the thing they are looking at. State stays on the host.
 */
trait LowerClasses
{
    /**
     * Name of a class decl read through a ClassDecl-typed param. The
     * pre-pass holds the decl as a statically-unknown `$stmt->decl`;
     * reading `->name` off that erases to the wrong field offset under
     * self-host. Threading it through this typed param fixes the offset.
     */
    private function classDeclName(\Parser\Ast\ClassDecl $decl): string
    {
        return $decl->name;
    }

    /**
     * The declared shape of one method, straight off the AST. Type hints are kept
     * as the SOURCE STRING, not a lowered Type — see {@see \Compile\Mir\ParamMeta}.
     */
    private function buildMethodMeta(string $declaringClass, \Parser\Ast\MethodDecl $m): \Compile\Mir\MethodMeta
    {
        $params = [];
        foreach ($m->params as $p) {
            $params[] = new \Compile\Mir\ParamMeta(
                $p->name,
                $p->typeHint === null ? '' : $p->typeHint,
                $p->default !== null,
                $p->byRef,
                $p->variadic,
                $p->promoted !== '' || !isset(\Compile\Native\NativeLib::$promoted[$declaringClass . '::' . $p->name]) || $m->name !== '__construct' ? $p->promoted : 'public',
                $this->attrNames($p->attributes),
                $p->docComment ?? '',
            );
        }
        $meta = new \Compile\Mir\MethodMeta(
            $m->name,
            $m->visibility === '' ? 'public' : $m->visibility,
            $m->isStatic,
            $m->isAbstract,
            $m->isFinal,
            $this->methodDeclReturnType($m) ?? '', // not `(string)`: the pinned 0.19.0 leaves a null `?string` call result null under the cast
            $params,
            $this->attrNames($m->attributes),
            $declaringClass,
        );
        $code = $this->classTemplateCode($m->docComment, $m->params);
        if ($code >= 0) {
            $meta->tplClassArg = \intdiv($code, 2);
            $meta->tplNullable = $code % 2 === 1;
        }
        $meta->docReturn = \Semantic\DocNames::rawTag($m->docComment, '@return', '') !== null;
        return $meta;
    }

    /**
     * `use T { m as x; }` — the MethodDecl the alias renames. `$a->trait` is
     * optional in the syntax (`m as x;`), so an empty trait searches every used
     * trait, first match wins, which is what PHP's own resolution does when the
     * name is unambiguous.
     */
    private function traitAliasSource(\Parser\Ast\ClassDecl $decl, \Parser\Ast\TraitAdaptation $a): ?\Parser\Ast\MethodDecl
    {
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $tn = \ltrim($traitName, '\\');
            if ($a->trait !== '' && $tn !== \ltrim($a->trait, '\\')) { continue; }
            $td = $this->traitTable[$tn] ?? null;
            if ($td === null) { continue; }
            foreach ($td->methods as $tm) {
                if ($tm->name === $a->method) { return $tm; }
            }
        }
        return null;
    }

    /** Canonical attribute NAMES. The parser already resolves an attribute name
     *  to an FQN (`resolveClassName`: leading `\` stripped, `use ... as` aliases
     *  expanded, current namespace prepended); `attrFqn` only drops the leading
     *  backslash a `\Foo` spelling would still carry.
     *  @param \Parser\Ast\AttributeNode[] $attrs
     *  @return string[] */
    private function attrNames(array $attrs): array
    {
        $out = [];
        foreach ($attrs as $at) { $out[] = $this->attrFqn($at); }
        return $out;
    }

    /**
     * A typed scalar static with no default starts UNINITIALIZED, which a raw int / float slot cannot say
     * (`isset(self::$stdinIsInteractive)` read the zero as set, natively refused): it takes a cell slot, whose null
     * is that state (ponytail: a read before the first store answers null where php raises).
     */
    private function startsUninitScalar(\Parser\Ast\PropertyDecl $prop, Type $slot): bool
    {
        return $prop->default === null && $prop->typeHint !== null && $prop->typeHint !== '' && \in_array($slot->kind,
            [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_BOOL, Type::KIND_STRING], true);
    }

    /**
     * The declared shape of every property — instance and static — for
     * `ReflectionProperty`. Order mirrors what the property table emits and php
     * reports: inherited first (they own the lower slots), then this class's own
     * promoted-ctor + declared + trait-mixed properties. A redeclaration
     * overwrites the inherited entry so `declaringClass` names THIS class, as php
     * does.
     *
     * @return array<string, \Compile\Mir\PropertyMeta>
     */
    private function buildPropertyMeta(\Parser\Ast\ClassDecl $decl, string $parent): array
    {
        $out = [];
        if ($parent !== '' && isset($this->classTable[$parent])) {
            $own = $this->ownInstancePropNames($decl);
            $pcd = $this->classTable[$parent];
            foreach ($pcd->propertyMeta as $pn => $pm) {
                // preserves the ancestor as declaringClass
                $out[$pm->isStatic ? $pn : $this->inheritedSlotName($pcd, $pn, $own)] = $pm;
            }
        }
        foreach ($decl->methods as $m) {
            if ($m->name !== '__construct') { continue; }
            foreach ($m->params as $p) {
                if ($p->promoted === '') { continue; }
                $ro = ($p->promotedReadonly ?? false) || $decl->isReadonly;
                $out[$p->name] = new \Compile\Mir\PropertyMeta(
                    $p->name, $p->promoted, false, $ro,
                    $p->typeHint === null ? '' : $p->typeHint,
                    $p->default !== null, $decl->name,
                    $this->attrNames($p->attributes), $p->default instanceof \Parser\Ast\ArrayLit,
                    \Compile\Mir\PropertyMeta::effectiveSet($p->promoted, $p->promotedSetVisibility, $ro));
            }
        }
        foreach ($decl->properties as $prop) {
            $vis = $prop->visibility === '' ? 'public' : $prop->visibility;
            $ro = $prop->isReadonly || $decl->isReadonly;
            $out[$prop->name] = new \Compile\Mir\PropertyMeta(
                $prop->name, $vis, $prop->isStatic, $ro,
                $prop->typeHint === null ? '' : $prop->typeHint,
                $prop->default !== null, $decl->name,
                $this->attrNames($prop->attributes), $prop->default instanceof \Parser\Ast\ArrayLit,
                \Compile\Mir\PropertyMeta::effectiveSet($vis, $prop->setVisibility, $ro));
        }
        $seenTraitProp = [];
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $td = $this->traitTable[\ltrim($traitName, '\\')] ?? null;
            if ($td === null) { continue; }
            foreach ($td->properties as $tprop) {
                if (isset($out[$tprop->name]) && $out[$tprop->name]->declaringClass === $decl->name) { continue; }
                // A name an EARLIER trait already gave stands: the set spans
                // nested traits now, and php's first-provider-wins applies to
                // the metadata exactly as it does to the slot.
                if (isset($seenTraitProp[$tprop->name])) { continue; }
                $seenTraitProp[$tprop->name] = true;
                $vis = $tprop->visibility === '' ? 'public' : $tprop->visibility;
                $out[$tprop->name] = new \Compile\Mir\PropertyMeta(
                    $tprop->name, $vis, $tprop->isStatic, $tprop->isReadonly,
                    $tprop->typeHint === null ? '' : $tprop->typeHint,
                    $tprop->default !== null, $decl->name,
                    $this->attrNames($tprop->attributes), $tprop->default instanceof \Parser\Ast\ArrayLit,
                    \Compile\Mir\PropertyMeta::effectiveSet($vis, $tprop->setVisibility, $tprop->isReadonly));
            }
        }
        return $out;
    }

    /**
     * php's VIRTUAL hooked properties: every hook has a body and none touches
     * `$this->name`, so the property has no backing store and var_dump / (array) /
     * serialize leave it out. Inherited from the parent unless redeclared.
     *
     * @return array<string, bool>
     */
    private function virtualHookProps(\Parser\Ast\ClassDecl $decl, string $parent): array
    {
        $out = [];
        if ($parent !== '' && isset($this->classTable[$parent])) {
            $out = $this->classTable[$parent]->virtualProps;
        }
        foreach ($decl->properties as $prop) {
            if ($prop->isStatic) { continue; }
            unset($out[$prop->name]);
            if ($prop->hooks === []) { continue; }
            $virtual = true;
            foreach ($prop->hooks as $hook) {
                // `set => expr` is shorthand for `$this->prop = expr`: it writes the backing slot.
                if ($hook->kind === 'set' && $hook->exprBody !== null) { $virtual = false; break; }
                $w = new \Analyze\AstWalk(false);
                if ($hook->blockBody !== null) { $w->stmts($hook->blockBody->statements); }
                elseif ($hook->exprBody !== null) { $w->exprTree($hook->exprBody); }
                else { $virtual = false; break; }
                foreach ($w->exprs as $e) {
                    if ($e instanceof \Parser\Ast\PropertyAccess && $e->property === $prop->name
                        && $e->object instanceof \Parser\Ast\Variable && $e->object->name === 'this') {
                        $virtual = false;
                        break 2;
                    }
                }
            }
            if ($virtual) { $out[$prop->name] = true; }
        }
        return $out;
    }

    /**
     * Properties that may still be uninitialized on a read, including typed
     * promoted properties if unserialize or reflection can skip the constructor.
     *
     * @param array<string, array{get: ?string, set: ?string}> $propHooks
     * @param array<string, bool> $ownSlots
     * @return array<string,bool>
     */
    private function maybeUninitProps(\Parser\Ast\ClassDecl $decl, string $parent, array $propHooks, array $ownSlots): array
    {
        $canSkipCtor = $this->includeUnserialize || $this->includeReflection;
        $out = [];
        if ($parent !== '' && isset($this->rawMaybeUninit[$parent])) {
            $pcd = $this->classTable[$parent];
            foreach ($this->rawMaybeUninit[$parent] as $pn => $_) {
                $out[$this->inheritedSlotName($pcd, $pn, $ownSlots)] = true;
            }
        }
        foreach ($decl->properties as $prop) {
            if ($prop->isStatic) { continue; }
            unset($out[$prop->name]);
            if ($prop->typeHint !== null && $prop->typeHint !== '' && $prop->default === null
                && !isset($propHooks[$prop->name])) {
                $out[$prop->name] = true;
            }
        }
        $own = [];
        foreach ($decl->properties as $prop) { $own[$prop->name] = true; }
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $td = $this->traitTable[\ltrim($traitName, '\\')] ?? null;
            if ($td === null) { continue; }
            foreach ($td->properties as $tprop) {
                if ($tprop->isStatic || isset($own[$tprop->name])) { continue; }
                $own[$tprop->name] = true;
                if ($tprop->typeHint !== null && $tprop->typeHint !== '' && $tprop->default === null) {
                    $out[$tprop->name] = true;
                }
            }
        }
        $ctor = null;
        foreach ($decl->methods as $m) {
            if ($m->name !== '__construct') { continue; }
            $ctor = $m;
            foreach ($m->params as $p) {
                if ($p->promoted === '') { continue; }
                if ($canSkipCtor && $p->typeHint !== null && $p->typeHint !== '') {
                    $out[$p->name] = true;
                } else {
                    unset($out[$p->name]);
                }
            }
        }
        $this->rawMaybeUninit[$decl->name] = $out;
        if ($canSkipCtor) { return $out; }
        // What the constructor DEFINITELY assigns before `$this` can be seen
        // is never read uninitialized, and pays no check.
        $assigned = [];
        if ($ctor !== null) {
            $assigned = $this->ctorDefinitelyAssigns($ctor, $parent);
        } elseif (!$this->traitDeclaresCtor($decl) && $parent !== '') {
            $assigned = $this->ctorAssigned[$parent] ?? [];
        }
        $this->ctorAssigned[$decl->name] = $assigned;
        foreach ($assigned as $pn => $_) { unset($out[$pn]); }
        return $out;
    }

    /** Typed props php starts uninitialized, before the ctor analysis, per class.
     *  @var array<string, array<string, bool>> */
    private array $rawMaybeUninit = [];

    /** Props each class's effective constructor definitely assigns.
     *  @var array<string, array<string, bool>> */
    private array $ctorAssigned = [];

    private function traitDeclaresCtor(\Parser\Ast\ClassDecl $decl): bool
    {
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $td = $this->traitTable[\ltrim($traitName, '\\')] ?? null;
            if ($td === null) { continue; }
            foreach ($td->methods as $tm) {
                if ($tm->name === '__construct') { return true; }
            }
        }
        return false;
    }

    /**
     * The `$this->p` a constructor assigns in its leading straight-line run,
     * before anything could observe the object: the scan stops at the first
     * statement that is not `$this->p = <expr>` / `$local = <expr>` /
     * `parent::__construct(…)` (which contributes what the parent's assigns,
     * and ends the run), or whose expression could reach `$this` (a method
     * call on it, a closure, `self::`…). Conservative: stopping early only
     * leaves a property checked.
     *
     * @return array<string, bool>
     */
    private function ctorDefinitelyAssigns(\Parser\Ast\MethodDecl $ctor, string $parent): array
    {
        $out = [];
        $body = $this->methodDeclBody($ctor);
        if ($body === null) { return $out; }
        foreach ($body->statements as $st) {
            if (!($st instanceof \Parser\Ast\ExpressionStmt)) { break; }
            $e = $st->expr;
            if ($e instanceof \Parser\Ast\Assign) {
                $t = $e->target;
                if (!$this->thisFreeExpr($e->value)) { break; }
                if ($t instanceof \Parser\Ast\PropertyAccess && !$t->nullsafe
                    && $t->object instanceof \Parser\Ast\Variable && $t->object->name === 'this') {
                    $out[$t->property] = true;
                    continue;
                }
                if ($t instanceof \Parser\Ast\Variable && $t->name !== 'this') { continue; }
                break;
            }
            if ($e instanceof \Parser\Ast\StaticCall && \strtolower($e->class) === 'parent'
                && \strtolower($e->method) === '__construct') {
                if ($this->thisFreeArgs($e->args) && $parent !== '') {
                    foreach ($this->ctorAssigned[$parent] ?? [] as $pn => $_) { $out[$pn] = true; }
                }
                break;
            }
            break;
        }
        return $out;
    }

    /** @param \Parser\Ast\Expr[] $args */
    private function thisFreeArgs(array $args): bool
    {
        foreach ($args as $a) {
            if (!$this->thisFreeExpr($a)) { return false; }
        }
        return true;
    }

    /** Whether evaluating `$e` cannot reach the object under construction: no
     *  `$this`, no closure (which binds it), no `self::` / `static::` /
     *  `parent::` call, no scope-reading builtin. Unknown shapes answer false. */
    private function thisFreeExpr(?\Parser\Ast\Expr $e): bool
    {
        if ($e === null) { return true; }
        if ($e instanceof \Parser\Ast\IntLiteral || $e instanceof \Parser\Ast\FloatLiteral
            || $e instanceof \Parser\Ast\StringLiteral || $e instanceof \Parser\Ast\BoolLiteral
            || $e instanceof \Parser\Ast\NullLiteral || $e instanceof \Parser\Ast\MagicConstant
            || $e instanceof \Parser\Ast\Identifier) {
            return true;
        }
        if ($e instanceof \Parser\Ast\Variable) { return $e->name !== 'this'; }
        if ($e instanceof \Parser\Ast\BinaryOp) { return $this->thisFreeExpr($e->left) && $this->thisFreeExpr($e->right); }
        if ($e instanceof \Parser\Ast\UnaryOp) { return $this->thisFreeExpr($e->operand); }
        if ($e instanceof \Parser\Ast\Cast) { return $this->thisFreeExpr($e->operand); }
        if ($e instanceof \Parser\Ast\InstanceofExpr) { return $this->thisFreeExpr($e->operand); }
        if ($e instanceof \Parser\Ast\NullCoalesce) { return $this->thisFreeExpr($e->left) && $this->thisFreeExpr($e->right); }
        if ($e instanceof \Parser\Ast\Ternary) {
            return $this->thisFreeExpr($e->condition) && $this->thisFreeExpr($e->then) && $this->thisFreeExpr($e->else);
        }
        if ($e instanceof \Parser\Ast\ArrayLit) {
            foreach ($e->elements as $el) {
                if ($el->byRef || !$this->thisFreeExpr($el->key) || !$this->thisFreeExpr($el->value)) { return false; }
            }
            return true;
        }
        if ($e instanceof \Parser\Ast\ArrayAccess) { return $this->thisFreeExpr($e->array) && $this->thisFreeExpr($e->index); }
        if ($e instanceof \Parser\Ast\PropertyAccess) { return $this->thisFreeExpr($e->object); }
        if ($e instanceof \Parser\Ast\NamedArg) { return $this->thisFreeExpr($e->value); }
        if ($e instanceof \Parser\Ast\Spread) { return $this->thisFreeExpr($e->value); }
        if ($e instanceof \Parser\Ast\NewExpr) {
            $c = \strtolower($e->class);
            return $c !== 'self' && $c !== 'static' && $c !== 'parent' && $this->thisFreeArgs($e->args);
        }
        if ($e instanceof \Parser\Ast\StaticAccess) { return true; }
        if ($e instanceof \Parser\Ast\StaticCall) {
            $c = \strtolower($e->class);
            return $c !== 'self' && $c !== 'static' && $c !== 'parent' && $this->thisFreeArgs($e->args);
        }
        if ($e instanceof \Parser\Ast\MethodCallExpr) { return $this->thisFreeExpr($e->object) && $this->thisFreeArgs($e->args); }
        if ($e instanceof \Parser\Ast\CallExpr) {
            $f = \strtolower(\ltrim($e->function, '\\'));
            if ($f === 'func_get_args' || $f === 'func_get_arg' || $f === 'get_defined_vars' || $f === 'compact'
                || $f === 'extract' || $f === 'debug_backtrace' || $f === 'get_object_vars' || $f === 'get_class'
                || $f === 'get_called_class') {
                return false;
            }
            return $this->thisFreeArgs($e->args);
        }
        return false;
    }

    /**
     * Instance properties `$decl` itself provides: promoted, declared, mixed in.
     * @return array<string, bool>
     */
    private function ownInstancePropNames(\Parser\Ast\ClassDecl $decl): array
    {
        $own = [];
        foreach ($decl->methods as $m) {
            if ($m->name !== '__construct') { continue; }
            foreach ($m->params as $p) {
                if ($p->promoted !== '') { $own[$p->name] = true; }
            }
        }
        foreach ($decl->properties as $prop) {
            if (!$prop->isStatic) { $own[$prop->name] = true; }
        }
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $td = $this->traitTable[\ltrim($traitName, '\\')] ?? null;
            if ($td === null) { continue; }
            foreach ($td->properties as $tprop) {
                if (!$tprop->isStatic) { $own[$tprop->name] = true; }
            }
        }
        return $own;
    }

    /**
     * What `$pcd`'s slot `$pn` is called in a subclass providing `$own`. A
     * redeclared private is a second property, not the same one (php gives each
     * class its own slot); anything else keeps its name and shares the slot.
     * @param array<string, bool> $own
     */
    private function inheritedSlotName(ClassDef $pcd, string $pn, array $own): string
    {
        if (!isset($own[$pn])) { return $pn; }
        $pm = $pcd->propertyMeta[$pn] ?? null;
        if ($pm === null || $pm->visibility !== 'private') { return $pn; }
        return ClassDef::shadowSlot($pm->declaringClass !== '' ? $pm->declaringClass : $pcd->name, $pn);
    }

    private function buildClassDef(\Parser\Ast\ClassDecl $decl, int $classId): ClassDef
    {
        $this->currentDeclNamespace = $this->nsOf($decl->name);
        $this->currentDeclAliases = $decl->useAliases;
        // Set the class context so `self` / `static` / `parent` in a
        // property or promoted-ctor-param type hint resolves to obj<Class>
        // (else lowerTypeHint erases it to unknown → method dispatch on the
        // property can't find a return flavor). Restored before return.
        $savedLowerClass = $this->currentLowerClass;
        $this->currentLowerClass = $decl->name;
        // `@template T` — in scope for every property / param / return hint of
        // this class, so `T` and `T[]` lower to a typevar rather than erasing.
        $savedTypeParams = $this->currentTypeParams;
        $savedTypeBounds = $this->currentTypeBounds;
        $savedTypeSubst = $this->currentTypeSubst;
        // A generic TRAIT's parameter is bound HERE, at the copy — see
        // {@see traitTypeSubst}. A REIFIED class's own parameter is bound the
        // same way ({@see LowerReify}): the copy IS the binding, so `T` lowers
        // straight to the concrete type and never becomes a type variable.
        $this->currentTypeSubst = $this->memberTypeSubst($decl);
        $this->pendingTypeBounds = [];
        $this->pendingTypeDefaults = [];
        $this->currentTypeParams = $this->docTemplates($decl->docComment);
        // Lower the bounds FIRST: `lowerTypeHint` consults them when it turns a
        // `T` into a typevar, and the typevar's erasure depends on them.
        $this->currentTypeBounds = [];
        foreach ($this->pendingTypeBounds as $tp => $hint) {
            $this->currentTypeBounds[$tp] = $this->lowerTypeHint($hint);
        }
        $names = [];
        $types = [];
        $arrHinted = [];
        /** @var array<string, bool> $neverObj */
        $neverObj = [];
        $docList = [];
        /** @var array<string, bool> $guessed */
        $guessed = [];
        $roProps = [];
        // Single inheritance: prepend the parent's properties so the
        // subclass instance shares the parent's field offsets, then
        // append the subclass's own. Parent is assumed already built
        // (declared earlier in source — the common case).
        $parent = '';
        if ($decl->extends !== []) {
            $parent = \ltrim($decl->extends[0], '\\');
        }
        $own = [];
        if ($parent !== '' && isset($this->classTable[$parent])) {
            $pcd = $this->classTable[$parent];
            $own = $this->ownInstancePropNames($decl);
            foreach ($pcd->propertyNames as $pn) {
                $slot = $this->inheritedSlotName($pcd, $pn, $own);
                $names[] = $slot;
                $types[$slot] = $pcd->propertyTypes[$pn] ?? Type::unknown();
                $arrHinted[$slot] = $pcd->propertyArrayHinted[$pn] ?? false;
                $neverObj[$slot] = $pcd->propertyNeverObject[$pn] ?? false;
                $docList[$slot] = $pcd->propertyDocList[$pn] ?? false;
                if ($pcd->propertyElemGuessed[$pn] ?? false) { $guessed[$slot] = true; }
                // readonly is NOT propagated: `readonlyDeclClass` walks the parent
                // chain so the ORIGINAL declaring class drives the scope check
                // (only it may write the slot).
            }
        }
        /** @var string[] $promNew */
        $promNew = [];
        $ctorSpan = null;
        foreach ($decl->methods as $m) {
            if ($m->name === '__construct') {
                $ctorSpan = $m->span;
                $this->currentDeclAliases = $m->useAliases;
                foreach ($m->params as $p) {
                    if ($p->promoted !== '') {
                        // A promoted param that REDECLARES an inherited property
                        // keeps the parent's slot — see the note below.
                        if (!isset($types[$p->name])) { $names[] = $p->name; $promNew[] = $p->name; }
                        $pdoc = $this->docTagType($m->docComment, '@param', $p->name) ?? \Analyze\DocType::promotedVar($p);
                        $peff = $this->effectiveHint($p->typeHint, $pdoc);
                        $types[$p->name] = $this->lowerTypeHint($peff)->eraseTypeVars();
                        // untyped promoted param is `mixed`, same as an untyped property
                        if ($peff === null || $peff === '') { $types[$p->name] = Type::cell(); }
                        $arrHinted[$p->name] = $this->isBareArrayHint($peff) || $types[$p->name]->isArray();
                        $neverObj[$p->name] = $this->hintNeverObject($peff);
                        $docList[$p->name] = $this->isElemOnlyArrayDoc($peff);
                        if (($p->promotedReadonly ?? false) || $decl->isReadonly) { $roProps[$p->name] = true; }
                    }
                }
            }
        }
        $spNames = [];
        $spTypes = [];
        // php slots a promoted param where the constructor sits in the class
        // body: after the instance properties declared before it, ahead of the rest.
        $promBefore = '';
        foreach ($decl->properties as $prop) {
            if ($promBefore === '' && $ctorSpan !== null && !$prop->isStatic && !isset($types[$prop->name])
                && ($prop->span->line > $ctorSpan->line
                    || ($prop->span->line === $ctorSpan->line && $prop->span->column > $ctorSpan->column))) {
                $promBefore = $prop->name;
            }
            $this->currentDeclAliases = $prop->useAliases;
            $vdoc = $this->docTagType($prop->docComment, '@var', '');
            $veff = $this->effectiveHint($prop->typeHint, $vdoc);
            // `@var T[]` erases in the shared body (as it did before generics);
            // the binding lives at the use site, not in the class's layout.
            $pt = $this->lowerTypeHint($veff)->eraseTypeVars();
            // Bare `array` with no docblock: recover the element type from a
            // homogeneous list-literal default, else from how the class's methods
            // push into it (usage inference) — both keep reads typed instead of
            // erased. Static props keep the default-only recovery (no $this stores).
            unset($guessed[$prop->name]);
            if ($this->isBareArrayHint($veff)) {
                $this->propStoreStrKey = false;
                $elem = $prop->default !== null ? $this->inferBareArrayPropElem($prop->default) : null;
                if ($elem !== null && !$prop->isStatic) { $guessed[$prop->name] = true; }
                if ($elem === null && !$prop->isStatic) {
                    $elem = $this->inferPropElemFromStores($decl, $prop->name);
                }
                if ($elem !== null) {
                    $pt = $this->propStoreStrKey ? Type::assoc(Type::string_(), $elem) : Type::vec($elem);
                }
            }
            if ($prop->isStatic) {
                // A bare `array` hint erases to KIND_UNKNOWN, which is ALSO what
                // an unhinted static lowers to — and an unhinted static is a
                // `mixed` (cell) slot ({@see LowerFromAst::staticPropRef}) while a
                // bare-array one holds a raw array pointer whose element type
                // InferScans recovers from the stores. Keep the two apart here:
                // the hinted slot is an ERASED ARRAY, never a cell.
                if ($pt->kind === Type::KIND_UNKNOWN && $this->isBareArrayHint($veff)) {
                    $pt = Type::vec(Type::unknown());
                }
                if ($this->startsUninitScalar($prop, $pt)) { $pt = Type::cell(); }
                // A REIFIED specialization declares NO static of its own: PHP has
                // ONE static slot per class, shared by every binding of it, and a
                // spec that registered its own would silently give each binding a
                // private counter. Registering nothing makes the declaring-class
                // walk (staticPropDeclClass) climb straight to the origin, which
                // owns the one slot. {@see LowerReify}
                if ($this->isReifiedDecl($decl)) { continue; }
                $spNames[] = $prop->name;
                $spTypes[] = $pt;
                $this->staticProps[$decl->name . '::' . $prop->name] = true;
                $this->staticPropTypes[$decl->name . '::' . $prop->name] = $pt;
                continue;
            }
            // A subclass REDECLARING a parent property shares the parent's slot,
            // as php does — appending a second entry under the same name gave the
            // class two slots for one property. The later one won every lookup,
            // so the layout grew by a word and every field the parent's
            // constructor wrote past that point landed on the wrong offset
            // (an inherited promoted ctor param read back as 0).
            if (!isset($types[$prop->name])) { $names[] = $prop->name; }
            // An UNTYPED property IS `mixed` — php's own rule, not an
            // approximation of one. Lowering it to UNKNOWN left the slot holding a
            // RAW word that only a STATICALLY-typed reader could interpret, and
            // the two writers already disagreed about it: the static store wrote
            // raw while emitCellStoreProperty (the erased receiver's path) boxed.
            // So an erased read — a `: mixed` return, a mixed property, an array
            // element — reached emitFixedPropLoad, whose contract is a TAGGED
            // CELL, and got the bare word instead: `public $id = 5` read back as
            // float(2.5E-323) and a string slot as a denormal double.
            //
            // A cell slot is exactly what a declared `public mixed $x` already
            // uses, and that one round-trips through every path. Statics are left
            // alone deliberately: they are external-linkage globals here, so their
            // repr is a linking contract and not this pass's to change.
            if ($veff === null || $veff === '') {
                // …but a REDECLARATION shares the parent's slot, and the parent's methods
                // read it in the parent's representation: a `@var array` parent slot is
                // a raw array, so a subclass's bare `protected $casts = [..]` boxing it
                // handed Eloquent's `array_merge($this->casts, …)` a tagged word.
                $pt = isset($types[$prop->name]) ? $types[$prop->name] : Type::cell();
            }
            $types[$prop->name] = $pt;
            $arrHinted[$prop->name] = $this->isBareArrayHint($veff) || $pt->isArray();
            $neverObj[$prop->name] = $this->hintNeverObject($veff);
            $docList[$prop->name] = $this->isElemOnlyArrayDoc($veff);
            if ($prop->isReadonly || $decl->isReadonly) { $roProps[$prop->name] = true; }
        }
        if ($promNew !== []) {
            $kept = [];
            foreach ($names as $n) {
                if (\in_array($n, $promNew, true)) { continue; }
                if ($n === $promBefore) {
                    foreach ($promNew as $pn) { $kept[] = $pn; }
                }
                $kept[] = $n;
            }
            if ($promBefore === '') {
                foreach ($promNew as $pn) { $kept[] = $pn; }
            }
            $names = $kept;
        }
        // STATIC trait properties, mixed in the same way. php gives every using
        // class its OWN slot for a trait's static — the trait is a compile-time
        // copy, not shared storage — so registering under this class's name is
        // exactly right, and two classes using one trait get two counters as
        // they should. Without it `self::$traitStatic` had no registration at
        // all and lowering refused the whole expression ("unsupported
        // expression kind StaticAccess"), which hard-blocked tier 2:
        // symfony/cache's AbstractAdapter keeps its `$createCacheItem` and
        // `$mergeByLifetime` closures in statics inherited from
        // AbstractAdapterTrait. The class's own property still wins on conflict.
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $tn = \ltrim($traitName, '\\');
            $td = $this->traitTable[$tn] ?? null;
            if ($td === null) { continue; }
            if ($this->isReifiedDecl($decl)) { continue; }
            foreach ($td->properties as $tprop) {
                if (!$tprop->isStatic) { continue; }
                if (isset($this->staticProps[$decl->name . '::' . $tprop->name])) { continue; }
                $this->currentDeclAliases = $tprop->useAliases;
                $tvdoc = $this->docTagType($tprop->docComment, '@var', '');
                $tveff = $this->effectiveHint($tprop->typeHint, $tvdoc);
                $tpt = $this->lowerTypeHint($tveff)->eraseTypeVars();
                if ($this->startsUninitScalar($tprop, $tpt)) { $tpt = Type::cell(); }
                $spNames[] = $tprop->name;
                $spTypes[] = $tpt;
                $this->staticProps[$decl->name . '::' . $tprop->name] = true;
                $this->staticPropTypes[$decl->name . '::' . $tprop->name] = $tpt;
            }
        }
        // Mixed-in trait properties extend the class's layout (PHP appends
        // them after the class's own fields). Without this they get no slot,
        // so `$this->traitProp` inside a trait method reads a wrong offset →
        // heap corruption (e.g. a string slot that lands on an obj/vec tag →
        // strcmp-on-RC_TAG_MAGIC abort). The class's own property wins on
        // conflict.
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $tn = \ltrim($traitName, '\\');
            $td = $this->traitTable[$tn] ?? null;
            if ($td === null) { continue; }
            foreach ($td->properties as $tprop) {
                if ($tprop->isStatic) { continue; }
                if (isset($types[$tprop->name])) { continue; }
                $this->currentDeclAliases = $tprop->useAliases;
                $tvdoc = $this->docTagType($tprop->docComment, '@var', '');
                $tveff = $this->effectiveHint($tprop->typeHint, $tvdoc);
                $names[] = $tprop->name;
                // Untyped is `mixed` here too — a mixed-in property reaches the
                // same erased read path as a declared one, and answered the same
                // denormal double for `public $id = 5`. The rule lives in both
                // places because the layouts are built by two separate walks.
                $types[$tprop->name] = ($tveff === null || $tveff === '')
                    ? Type::cell() : $this->lowerTypeHint($tveff);
                // The per-slot facts every array-property scan keys on. Without
                // them a trait's `?array $configuration` looked un-hinted, so a
                // whole store of a cell-valued array never widened the slot off
                // its doc shape (`array{strategy: 'a'|'b'}` → assoc[string,
                // string]) and the element write released a tagged cell as a
                // raw string (php-cs-fixer ConfigurableFixerTrait).
                $arrHinted[$tprop->name] = $this->isBareArrayHint($tveff) || $types[$tprop->name]->isArray();
                $neverObj[$tprop->name] = $this->hintNeverObject($tveff);
                $docList[$tprop->name] = $this->isElemOnlyArrayDoc($tveff);
                if ($tprop->isReadonly) { $roProps[$tprop->name] = true; }
            }
        }
        // PHP 8.4 property hooks: inherit the parent's map, then record each
        // hooked property's get/set accessor symbol. The property keeps its
        // storage slot (allocated above) — a virtual hook just never uses it.
        $propHooks = [];
        if ($parent !== '' && isset($this->classTable[$parent])) {
            foreach ($this->classTable[$parent]->propHooks as $pn => $ph) {
                $propHooks[$pn] = $ph;
            }
        }
        $methodNames = [];
        foreach ($decl->properties as $prop) {
            if ($prop->isStatic || $prop->hooks === []) { continue; }
            // Empty-string = absent hook (never null — a null assoc value trips
            // the self-host missing-key-reads-false hazard downstream).
            $get = '';
            $set = '';
            foreach ($prop->hooks as $hook) {
                $sym = $decl->name . '____hook_' . $prop->name . '_' . $hook->kind;
                if ($hook->kind === 'get') { $get = $sym; $methodNames['__hook_' . $prop->name . '_get'] = true; }
                if ($hook->kind === 'set') { $set = $sym; $methodNames['__hook_' . $prop->name . '_set'] = true; }
            }
            $propHooks[$prop->name] = ['get' => $get, 'set' => $set];
        }
        $methodMeta = [];
        $ownMethods = [];
        foreach ($decl->methods as $m) {
            $methodNames[$m->name] = true;
            $ownMethods[$m->name] = true;
            $methodMeta[$m->name] = $this->buildMethodMeta($decl->name, $m);
        }
        // Mixed-in trait methods count as the class's own (for dispatch
        // + ctor resolution); the class's own method wins on conflict.
        // `use … { A::m insteadof B; }` excludes the loser; `m as x;` adds an alias.
        $excluded = $this->traitExclusions($decl);
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $tn = \ltrim($traitName, '\\');
            $td = $this->traitTable[$tn] ?? null;
            if ($td === null) { continue; }
            foreach ($td->methods as $tm) {
                if (isset($excluded[$tn . '::' . $tm->name])) { continue; }
                // An ABSTRACT trait method is a requirement, not a provider: php
                // satisfies it with the inherited implementation. Registered as
                // the class's own it shadowed the parent's body, and dispatch
                // went to a symbol nobody emits — php-cs-fixer's fixers `use
                // ConfigurableFixerTrait` (abstract getName) over AbstractFixer's.
                if ($tm->isAbstract && $parent !== '' && isset($this->classTable[$parent])
                    && isset($this->classTable[$parent]->methodMeta[$tm->name])) { continue; }
                if (!isset($methodNames[$tm->name])) { $methodNames[$tm->name] = true; }
                // A trait method mixed in is reported by PHP as declared on the
                // USING class, not the trait — unlike an inherited one. The
                // class's own declaration always wins; a trait's beats a parent's.
                if (!isset($ownMethods[$tm->name])) {
                    $methodMeta[$tm->name] = $this->buildMethodMeta($decl->name, $tm);
                }
            }
        }
        foreach ($this->effectiveAdaptations($decl) as $a) {
            if ($a->kind === 'as' && $a->alias !== '') {
                $methodNames[$a->alias] = true;
                // The alias is the same declaration under a second name.
                $src = $this->traitAliasSource($this->adaptScope[\spl_object_id($a)] ?? $decl, $a);
                if ($src !== null) {
                    $am = $this->buildMethodMeta($decl->name, $src);
                    $am->name = $a->alias;
                    if ($a->visibility !== '') { $am->visibility = $a->visibility; }
                    $methodMeta[$a->alias] = $am;
                }
            }
        }
        // Inherited methods LAST, and only where this class did not redeclare
        // them: PHP's getMethods() reports own-then-trait-then-inherited, and
        // that order is observable. A non-overridden method keeps its ancestor
        // as declaringClass; an override was already recorded above with this
        // class as the declarer.
        if ($parent !== '' && isset($this->classTable[$parent])) {
            foreach ($this->classTable[$parent]->methodMeta as $mn => $mm) {
                if (isset($methodMeta[$mn])) { continue; }
                $methodMeta[$mn] = $mm;
            }
        }

        // The TRANSITIVE closure, not just the `implements` line: an interface
        // may extend others (`WrappableOutputFormatterInterface extends
        // OutputFormatterInterface`), and the ClassDef list is what
        // `classImplements` / `classIsA` walk. With only the direct names,
        // `$impl instanceof BaseInterface` answered FALSE for every class that
        // reaches the base through a derived one — and the same lookup drives
        // the interface-typed clone dispatch and the catch matcher.
        $inames = [];
        $ivisited = [];
        $this->collectInterfaceNames($this->declName($decl), $inames, $ivisited);
        $ifaces = [];
        foreach ($decl->implements as $i) { $ifaces[] = \ltrim($i, '\\'); }
        foreach ($inames as $iname => $_) {
            if (!\in_array($iname, $ifaces, true)) { $ifaces[] = $iname; }
        }
        // Register a module global cell per static property (initialised
        // to its literal default, or 0). Set the class context so a
        // default like `self::CONST` resolves against this class.
        $prevLowerClass = $this->currentLowerClass;
        $this->currentLowerClass = $decl->name;
        foreach ($decl->properties as $prop) {
            if (!$prop->isStatic) { continue; }
            // The origin already owns the one slot (see above) — a second global
            // per specialization is exactly the bug.
            if ($this->isReifiedDecl($decl)) { continue; }
            // A CELL-typed cell (`mixed`) carries its type in a NaN tag, so its
            // null must be the BOXED null, not raw 0 — otherwise the untouched
            // property reads back as int 0 and `=== null` is FALSE for a value
            // nobody ever assigned. {@see MemoryAbi::CELL_NULL}
            $spt = $this->staticPropTypes[$decl->name . '::' . $prop->name] ?? null;
            $isCellProp = $spt !== null
                && ($spt->kind === Type::KIND_CELL || $spt->kind === Type::KIND_UNKNOWN);
            if ($prop->default === null) {
                $def = $isCellProp
                    ? new IntConst(\Compile\MemoryAbi::CELL_NULL, Type::int_())
                    : new IntConst(0, Type::int_());
            } else {
                $def = $this->lowerExpr($prop->default);
                if ($isCellProp && $def->kind === Node::KIND_NULL_CONST) {
                    // Already the BOXED null word — never hand it to
                    // cellDefault(), which would box the sentinel a second time.
                    $def = new IntConst(\Compile\MemoryAbi::CELL_NULL, Type::int_());
                } else {
                    $def = $this->cellDefault($isCellProp, $def, $spt);
                }
            }
            // A PRELUDE class's cell must coalesce, not collide: the prelude is
            // compiled into every module, so stdlib.o and the user's .o both
            // define this symbol ({@see Module::$globalIsPrelude}).
            $this->module->addGlobalCell(
                '@' . $this->sanitizeSym($decl->name . '__sp_' . $prop->name),
                $def,
                $this->inPreludeClass,
                $this->isExternClassName($decl->name),
            );
        }
        // The cells for STATIC TRAIT properties, which the loop above cannot see
        // — it walks the class's OWN declarations. Registering the slot without
        // emitting its cell left `load i64, ptr @C__sp_x` against a global
        // nothing defined, so the two have to move together. addGlobalCell is
        // idempotent by name and the class's own pass ran first, which is what
        // keeps "the class's own property wins" true here as well.
        if (!$this->isReifiedDecl($decl)) {
            foreach ($this->usedTraitsFlat($decl) as $traitName) {
                $td = $this->traitTable[\ltrim($traitName, '\\')] ?? null;
                if ($td === null) { continue; }
                foreach ($td->properties as $tprop) {
                    if (!$tprop->isStatic) { continue; }
                    $tspt = $this->staticPropTypes[$decl->name . '::' . $tprop->name] ?? null;
                    $tIsCell = $tspt !== null
                        && ($tspt->kind === Type::KIND_CELL || $tspt->kind === Type::KIND_UNKNOWN);
                    if ($tprop->default === null) {
                        $tdef = $tIsCell
                            ? new IntConst(\Compile\MemoryAbi::CELL_NULL, Type::int_())
                            : new IntConst(0, Type::int_());
                    } else {
                        $tdef = $this->lowerExpr($tprop->default);
                        if ($tIsCell && $tdef->kind === Node::KIND_NULL_CONST) {
                            $tdef = new IntConst(\Compile\MemoryAbi::CELL_NULL, Type::int_());
                        } else {
                            $tdef = $this->cellDefault($tIsCell, $tdef, $tspt);
                        }
                    }
                    $this->module->addGlobalCell(
                        '@' . $this->sanitizeSym($decl->name . '__sp_' . $tprop->name),
                        $tdef,
                        $this->inPreludeClass,
                    );
                }
            }
        }
        $this->currentLowerClass = $prevLowerClass;
        // native lays a `#[Struct]` out as a plain object: Zend, the oracle, ignores the attribute (no headerless values there)
        $isStruct = $this->hasStructAttr($decl->attributes) && \Manticore\CompileArgs::$backend !== 'native';
        // #[AllowDynamicProperties] is INHERITED (php 8.2+). Without this a
        // subclass of a bag class had no bag slot, so an undeclared store on it
        // fell through to the fixed-slot path and WROTE A DECLARED SLOT —
        // `$d->added = true` landed in `int $declared`, and the bag was missing
        // from var_dump / serialize / var_export.
        $hasBag = $this->hasDynamicPropsAttr($decl->attributes)
            || ($parent !== '' && isset($this->classTable[$parent])
                && $this->classTable[$parent]->usesBag());
        $this->currentLowerClass = $savedLowerClass;
        $propMeta = $this->buildPropertyMeta($decl, $parent);
        $cd = new ClassDef($decl->name, $classId, $names, $types, $methodNames, $parent, $ifaces, $spNames, $spTypes, $isStruct, $hasBag, $propHooks);
        $cd->propertyArrayHinted = $arrHinted;
        $cd->propertyNeverObject = $neverObj;
        $cd->propertyDocList = $docList;
        $cd->propertyElemGuessed = $guessed;
        $cd->propertyReadonly = $roProps;
        $cd->propertyMeta = $propMeta;
        $cd->propertyMaybeUninit = $this->maybeUninitProps($decl, $parent, $propHooks, $own);
        $cd->virtualProps = $this->virtualHookProps($decl, $parent);
        $cd->methodMeta = $methodMeta;
        $cd->attributes = $this->attrNames($decl->attributes);
        foreach ($decl->consts as $const) {
            // A reflection row for every constant that is not a plain public one, attributed or not.
            $vis = $const->visibility === '' ? 'public' : $const->visibility;
            if ($const->attributes !== [] || $vis !== 'public' || $const->isFinal) {
                $cd->constAttributes[$const->name] = $this->attrNames($const->attributes);
                $cd->constModifiers[$const->name] = [$vis, $const->isFinal];
            }
        }
        $cd->isFinal = $decl->isFinal;
        $cd->isReadonlyClass = $decl->isReadonly;
        $cd->isAbstract = $decl->isAbstract;
        // Narrow slots: a property declared as a `#[TypeDef(repr: 'u8')]` occupies
        // ONE byte, not a word. This is where `repr` stops being a validated label
        // and starts costing what it says. In a register a narrow type buys nothing
        // — a register is 64 bits either way — so a slot is the only place the
        // promise can be kept.
        foreach ($names as $pname) {
            $pt = $types[$pname] ?? null;
            if ($pt === null) { continue; }
            $tdCls = $pt->typeDefClass();
            if ($tdCls === null) { continue; }
            $repr = $this->typeDefReprs[$tdCls] ?? '';
            $w = $this->reprWidth($repr);
            if ($w === 8) { continue; }
            $cd->propertyWidths[$pname] = $w;
            $cd->propertySigned[$pname] = $this->reprSigned($repr);
            $cd->propertyFloat32[$pname] = $repr === 'f32';
        }
        $cd->typeParams = $this->currentTypeParams;
        $cd->typeParamBounds = $this->currentTypeBounds;
        foreach ($this->pendingTypeDefaults as $tp => $hint) {
            $cd->typeParamDefaults[$tp] = $this->lowerTypeHint($hint);
        }
        // `@extends Base<T>` — how this class binds its generic parent. Read while
        // its own `@template` params are still in scope, so a `T` here resolves to
        // a typevar that climbing the chain can substitute.
        $ext = $this->docTagType($decl->docComment, '@extends', '');
        if ($ext !== null && $ext !== '') {
            $et = $this->lowerTypeHint($ext);
            if ($et->kind === Type::KIND_OBJ) { $cd->parentTypeArgs = $et->typeArgs; }
        }
        $this->currentTypeParams = $savedTypeParams;
        $this->currentTypeBounds = $savedTypeBounds;
        $this->currentTypeSubst = $savedTypeSubst;
        return $cd;
    }

    /**
     * A CELL static property's SCALAR default has to reach the slot NaN-boxed.
     * The null case is handled above with the constant {@see MemoryAbi::CELL_NULL},
     * but `public static mixed $n = 0;` lowered its `0` raw — and a raw word in a
     * cell slot is read as an untagged double by every tag consumer, so
     * `var_dump(T::$n)` printed `float(0)` and a string default printed
     * `float(2.1E-314)` (its pointer). Wrapping it in `__mir_to_cell` moves the
     * initialiser off the link-time-constant path onto the runtime one
     * ({@see Passes\EmitLlvmModule::emitGlobalRuntimeInits}, which runs at
     * `__main` entry before any statement), where the REAL boxing helpers run —
     * rather than open-coding the NaN encoding a second time, which is how two
     * spellings of one encoding drift apart.
     *
     * A float default needs no wrap: an untagged double already IS a valid cell.
     */
    private function cellDefault(bool $isCellProp, Node $def, ?Type $slot = null): Node
    {
        $k = $def->kind;
        // An array slot's literal is never seen by InferTypes either: untyped,
        // `['f' => true, 'n' => 3]` was built with its elements RAW under no
        // element hint, and every erased reader (`foreach`, `array_merge`)
        // decoded the raw `1` as a double (sebastian/diff's
        // `StrictUnifiedDiffOutputBuilder::$default`). Only where the slot
        // itself leaves the elements open — erased, cell, or a shape whose
        // fields decode by hint; a declared `array<string, array{…}>` already
        // names its element and its readers take it raw.
        if (!$isCellProp) {
            if ($k === Node::KIND_ARRAY_LIT) { $this->typeStaticLit($def, $slot); }
            return $def;
        }
        // A float default is its own cell (canonical NaN-boxing); an ARRAY
        // literal must box like a scalar or the slot reads back a bare pointer
        // under a cell claim (`public static mixed $a = [1, 2]` var_dumped a
        // denormal float). The call is not a link-time constant, so the store
        // runs from emitGlobalRuntimeInits, as the scalar ones already do.
        if ($k !== Node::KIND_INT_CONST && $k !== Node::KIND_BOOL_CONST
            && $k !== Node::KIND_STRING_CONST && $k !== Node::KIND_ARRAY_LIT) {
            return $def;
        }
        // A global default is never seen by InferTypes, so the literal names
        // its own shape here: a homogeneous scalar list/map keeps that element
        // kind (the boxer rebuilds it as cells), anything else is a cell array.
        if ($k === Node::KIND_ARRAY_LIT) { $this->typeCellStaticLit($def); }
        return new \Compile\Mir\Call('__mir_to_cell', [$def], Type::cell());
    }

    /** A literal under a CELL slot, and every literal nested in it, names its own
     *  shape: an inner list left untyped was built with no element repr and read
     *  back through the outer cell as denormal floats. */
    private function typeCellStaticLit(\Compile\Mir\ArrayLit $lit): void
    {
        $lit->type = $this->staticDefaultLitType($lit);
        foreach ($lit->elements as $el) {
            if ($el->value instanceof \Compile\Mir\ArrayLit) { $this->typeCellStaticLit($el->value); }
        }
    }

    /** Type a static default literal and every literal nested in it: the slot's
     *  own type where it names a concrete element (its readers take that
     *  element raw), else the one its elements spell ({@see cellDefault}). */
    private function typeStaticLit(\Compile\Mir\ArrayLit $lit, ?Type $slot): void
    {
        $inner = null;
        $fields = null;
        if ($slot !== null && $slot->isShape()) {
            // A shape slot types the literal as the shape itself: each field's
            // nested literal takes that field's declared type.
            $lit->type = $slot;
            $fields = $slot->fields;
        } elseif ($slot !== null && !$this->staticLitElemsOpen($slot)) {
            $lit->type = $slot;
            $inner = $slot->element;
        } else {
            $lit->type = $this->staticDefaultLitType($lit);
        }
        foreach ($lit->elements as $el) {
            if (!($el->value instanceof \Compile\Mir\ArrayLit)) { continue; }
            $ft = $inner;
            if ($fields !== null && $el->key !== null
                && ($el->key->kind === Node::KIND_STRING_CONST || $el->key->kind === Node::KIND_INT_CONST)) {
                $ft = $fields[Type::shapeKey($el->key->value)] ?? null;
            }
            $this->typeStaticLit($el->value, $ft);
        }
    }

    /** Whether a static array slot of type `$slot` leaves its literal's element
     *  representation to the literal ({@see cellDefault}). */
    private function staticLitElemsOpen(?Type $slot): bool
    {
        if ($slot === null || $slot->isShape()) { return true; }
        if (!$slot->isArray()) { return true; }
        $e = $slot->element;
        return $e === null || $e->kind === Type::KIND_UNKNOWN || $e->kind === Type::KIND_CELL;
    }

    /** The static type of a static-default array literal, from its MIR
     *  elements ({@see cellDefault}). */
    private function staticDefaultLitType(\Compile\Mir\ArrayLit $lit): Type
    {
        $elemKind = -1;
        $allStrKeys = \count($lit->elements) > 0;
        foreach ($lit->elements as $el) {
            $vk = $el->value->kind;
            $code = $vk === Node::KIND_INT_CONST ? Type::KIND_INT
                : ($vk === Node::KIND_STRING_CONST ? Type::KIND_STRING
                : ($vk === Node::KIND_FLOAT_CONST ? Type::KIND_FLOAT
                : ($vk === Node::KIND_BOOL_CONST ? Type::KIND_BOOL : Type::KIND_CELL)));
            if ($elemKind === -1) { $elemKind = $code; }
            elseif ($elemKind !== $code) { $elemKind = Type::KIND_CELL; }
            if ($el->key === null || $el->key->kind !== Node::KIND_STRING_CONST) { $allStrKeys = false; }
        }
        $elem = $elemKind === Type::KIND_INT ? Type::int_()
            : ($elemKind === Type::KIND_STRING ? Type::string_()
            : ($elemKind === Type::KIND_FLOAT ? Type::float_()
            : ($elemKind === Type::KIND_BOOL ? Type::bool_() : Type::cell())));
        return $allStrKeys ? Type::assoc(Type::string_(), $elem) : Type::vec($elem);
    }

    /**
     * Whether a (mixed-in trait) property carries a non-static default.
     * Reads through a typed PropertyDecl param so `->default` resolves the
     * right offset under self-host (T5 pattern — an untyped foreach element
     * mis-reads the nullable-Expr field).
     */
    private function traitPropHasDefault(\Parser\Ast\PropertyDecl $tp): bool
    {
        return !$tp->isStatic && $tp->default !== null;
    }

    /** Default-init store for one inherited (parent-declared) property (typed-param T5). */
    private function inheritedPropDefaultStore(\Parser\Ast\PropertyDecl $prop, string $className, Type $pt, string $slot): StoreProperty
    {
        return new StoreProperty(
            new LoadLocal('this', Type::obj($className)),
            $slot,
            $this->lowerExpr($prop->default),
            $pt,
            $prop->hooks !== [],
        );
    }

    /**
     * The defaults a subclass inherits from an imported parent: a call to the
     * library's `__mc_defaults`, then null for each untyped property this class
     * redeclares without a default (php's redeclaration wins).
     *
     * @return \Compile\Mir\Node[]
     */
    private function externDefaultStores(\Parser\Ast\ClassDecl $decl, \Parser\Ast\ClassDecl $parent, string $pname): array
    {
        $out = [];
        foreach ($parent->methods as $m) {
            if ($m->name !== '__mc_defaults') { continue; }
            $out[] = new Call($pname . '____mc_defaults',
                [new LoadLocal('this', Type::obj($decl->name))], Type::void());
        }
        if ($out === []) { return $out; }
        foreach ($decl->properties as $prop) {
            if ($prop->isStatic || $prop->default !== null) { continue; }
            if ($prop->typeHint !== null && $prop->typeHint !== '') { continue; }
            $pm = $this->classTable[$pname]->propertyMeta[$prop->name] ?? null;
            if ($pm === null || !$pm->hasDefault || $pm->visibility === 'private') { continue; }
            $out[] = new StoreProperty(
                new LoadLocal('this', Type::obj($decl->name)),
                $prop->name,
                new NullConst(Type::null_()),
                Type::cell(),
            );
        }
        return $out;
    }

    /** Default-init store for one mixed-in trait property (typed-param T5). */
    private function traitPropDefaultStore(\Parser\Ast\PropertyDecl $tp, string $className, Type $pt, string $slot = ''): StoreProperty
    {
        return new StoreProperty(
            new LoadLocal('this', Type::obj($className)),
            $slot !== '' ? $slot : $tp->name,
            $this->lowerExpr($tp->default),
            $pt,
        );
    }

    /**
     * Stamp on the parts of an imported class the declaration cannot rebuild,
     * then assert the layout the library published is the layout this build
     * just computed.
     *
     * The assert is the point. Every other way the two can disagree — a missing
     * constant, a wrong visibility, a lost interface — degrades to a wrong
     * answer. Disagreeing about a property OFFSET does not: the library's
     * compiled constructor writes past the end of an instance this module
     * allocated, and the corruption surfaces in malloc, arbitrarily far from
     * the cause. {@see \Compile\Mir\ExternClassMeta}
     */
    private function applyExternMeta(ClassDef $cd, \Compile\Mir\ExternClassMeta $m): void
    {
        $cd->isExternClass = true;
        if ($cd->classId !== $m->classId) {
            throw new \RuntimeException(
                'manticore: class-id mismatch importing ' . $cd->name
                . ' — the library recorded ' . (string)$m->classId
                . ', this compiler derives ' . (string)$cd->classId
                . "\n  the two compilers disagree about stableClassId; rebuild the library.");
        }
        $cd->interfaces = $m->interfaces;
        $cd->propHooks = $m->propHooks;
        $cd->methodNames = $m->methodNames;
        $cd->methodMeta = $m->methodMeta;
        $cd->propertyMeta = $m->propertyMeta;
        // The library's LAYOUT is the slot order; `propertyMeta` is reflection
        // order (promoted first) and differs from it. Statics stay as the
        // declaration built them: the `.sig` carries each cell's representation.
        $importTypes = [];
        foreach ($m->propertyOrder as $pn) {
            $pm = $m->propertyMeta[$pn] ?? null;
            $importTypes[$pn] = $cd->propertyTypes[$pn] ?? ($pm === null || $pm->typeHint === ""
                ? Type::cell() : $this->lowerTypeHint($pm->typeHint));
        }
        $cd->propertyNames = $m->propertyOrder;
        $cd->propertyTypes = $importTypes;
        $cd->propertyArrayHinted = $m->propertyArrayHinted;
        $cd->propertyReadonly = $m->propertyReadonly;
        $cd->propertyWidths = $m->propertyWidths;
        $cd->propertySigned = $m->propertySigned;
        $cd->propertyFloat32 = $m->propertyFloat32;
        $cd->attributes = $m->attributes;
        $cd->isFinal = $m->isFinal;
        $cd->isReadonlyClass = $m->isReadonlyClass;
        $cd->isAbstract = $m->isAbstract;
        // Widths land BEFORE the offsets are recomputed below — propertyOffset
        // walks them, so checking first would measure the pre-stamp layout.
        $here = '';
        $sum = 0;
        foreach ($cd->propertyNames as $pn) {
            if ($here !== '') { $here = $here . ' '; }
            $off = $cd->propertyOffset($pn);
            $here = $here . $pn . '@' . (string)$off;
            $n = \strlen($pn);
            for ($i = 0; $i < $n; $i = $i + 1) {
                $sum = ($sum * 131 + \ord(\substr($pn, $i, 1))) % 1000000000000037;
            }
            $sum = ($sum * 131 + $off) % 1000000000000037;
            $sum = ($sum * 131 + $cd->propertyWidth($pn)) % 1000000000000037;
        }
        if ($sum !== $m->sum || $cd->instanceSize() !== $m->size
                || $cd->headerSize() !== $m->hdr || $cd->bagOffset() !== $m->bag) {
            throw new \RuntimeException(
                'manticore: ABI drift importing class ' . $cd->name
                . "\n  library layout: size=" . (string)$m->size . ' [' . $m->offsets . ']'
                . "\n  this build:     size=" . (string)$cd->instanceSize() . ' [' . $here . ']'
                . "\n  the library and this program disagree on the class layout"
                . ' — rebuild the library.');
        }
    }

    /**
     * Lower an IMPORTED class's methods to signatures only: one `declare`-shaped
     * {@see FunctionDef} per symbol the library's `.o` really defines, with the
     * body left empty.
     *
     * A separate path rather than a flag on {@see lowerClassMethods}, because
     * that one DROPS every method whose body is null — so a synthetic
     * declaration would produce no FunctionDef at all, and with it no
     * `declare`, no entry in the call-ABI tables, and silently uncoerced
     * arguments at every call site.
     */
    private function lowerExternClassMethods(\Parser\Ast\ClassDecl $decl, Module $module,
                                             \Compile\Mir\ExternClassMeta $meta): void
    {
        $this->currentLowerClass = $decl->name;
        $this->currentDeclNamespace = $this->nsOf($decl->name);
        $this->currentDeclAliases = $decl->useAliases;
        $this->currentTypeParams = [];
        $this->currentTypeBounds = [];
        $this->currentTypeSubst = [];
        foreach ($decl->methods as $m) {
            if (!isset($meta->symbolIsStatic[$m->name])) { continue; }
            $fnName = $decl->name . '__' . $m->name;
            $this->currentLowerFn = $m->name;
            $this->currentFnSym = $fnName;
            $params = [];
            if (!$m->isStatic) {
                $params[] = new Param(
                    name: 'this',
                    type: Type::obj($decl->name),
                    byRef: false,
                    variadic: false,
                );
            }
            foreach ($m->params as $p) {
                $isVariadic = (bool)($p->variadic ?? false);
                // The hint here is the `.sig`'s POST-PIPELINE type, not the one
                // the library's source spelled, so it goes through
                // lowerTypeHint unchanged — an empty string means the library
                // erased it to unknown and the dependent must erase it too.
                $pt = $isVariadic
                    ? $this->variadicPackType($p)
                    : $this->lowerTypeHint($p->typeHint);
                $fnp = new Param(
                    name: $p->name,
                    type: $pt,
                    byRef: $this->paramBindsByRef($p),
                    variadic: $isVariadic,
                    default: $p->default !== null ? ConstFold::foldOne($this->lowerExpr($p->default)) : null,
                );
                $fnp->refOut = (bool)($p->refOut ?? false);
                $fnp->cellArg = (bool)($p->cellArg ?? false);
                $fnp->refPack = $this->paramIsRefPack($p);
                $params[] = $fnp;
            }
            $fn = new FunctionDef(
                name: $fnName,
                params: $params,
                returnType: $this->lowerTypeHint($m->returnType),
                body: new Block([], Type::void()),
            );
            $fn->isExtern = true;
            $fn->returnArrayHinted = $this->isBareArrayReturnHint($m->returnType);
            $module->addFunction($fn);
            $this->methodOwner[$fnName] = $decl->name;
            $sep = $m->isStatic ? '::' : '->';
            $module->methodDisplay[$fnName] = $decl->name . $sep . $m->name;
        }
        $this->currentLowerClass = '';
        $this->currentFnSym = '';
    }

    /**
     * Lower each instance method into a `Class__method` MIR
     * function with `$this` as the implicit first param. The
     * constructor additionally gets synthetic `$this->p = $p`
     * stores for every promoted parameter, prepended to the body.
     */
    private function lowerClassMethods(\Parser\Ast\ClassDecl $decl, Module $module): void
    {
        if ($decl->span->file !== '') { $module->loweringFile = $decl->span->file; }
        // A plain CLASS with no ClassDef must stop HERE, with its name. Read
        // blind, the null went on to a ClassDef-typed parameter — a TypeError
        // under Zend but a SIGSEGV once self-built, several frames from the
        // cause, which is how a conditionally-declared class (registered
        // nowhere, see LowerFromAst::registerHoistedDecl) presented itself: a
        // bare rc=139 out of a whole-program build.
        //
        // An ENUM is exempt, and legitimately so: it only gets a ClassDef when
        // it declares methods, and a method-less one reaches here with none.
        // Every $cd read below is inside a loop over properties or methods, so
        // for that enum there is nothing to read — which is the invariant the
        // note just under this already relies on.
        if (($decl->kind ?? 'class') === 'class' && !isset($this->classTable[$decl->name])) {
            throw new \RuntimeException(
                'MIR.lower: no class definition for ' . $decl->name
                . ' — it was declared but never registered'
            );
        }
        $cd = $this->classTable[$decl->name] ?? null;
        $this->currentLowerClass = $decl->name;
        // An ENUM reaches this path but has no ClassDef in the class table, so
        // guard on the table itself — reading `$cd->typeParams` unconditionally
        // dereferences null (a warning under Zend, a SIGSEGV once self-built).
        $this->currentTypeParams = [];
        $this->currentTypeBounds = [];
        $this->currentTypeSubst = $this->memberTypeSubst($decl);
        if (isset($this->classTable[$decl->name])) {
            $this->currentTypeParams = $this->classTable[$decl->name]->typeParams;
            $this->currentTypeBounds = $this->classTable[$decl->name]->typeParamBounds;
        }
        $this->currentDeclNamespace = $this->nsOf($decl->name);
        $this->currentDeclAliases = $decl->useAliases;
        // Property-default stores (`public int $c = 7` → `$this->c = 7`),
        // applied at construction before the ctor body. Lowered into a
        // real function body so they pass through InferTypes like any
        // other node.
        /** @var \Compile\Mir\Node[] $defaultStores */
        $defaultStores = [];
        foreach ($decl->properties as $prop) {
            if ($prop->isStatic) { continue; }
            if ($prop->default === null) { continue; }
            $ptype = $cd->propertyTypes[$prop->name] ?? Type::unknown();
            // A hooked property's default initialises the backing slot DIRECTLY —
            // PHP does not route the default through the set hook.
            $defaultStores[] = new StoreProperty(
                new LoadLocal('this', Type::obj($decl->name)),
                $prop->name,
                $this->lowerExpr($prop->default),
                $ptype,
                $prop->hooks !== [],
            );
        }
        // Inherited property defaults: PHP applies EVERY declared default at
        // instantiation, not just the leaf class's. A subclass ctor (synthesized
        // or explicit) must therefore also initialise the parent chain's
        // defaulted properties — else an inherited `public string $k = 'x'` reads
        // back as 0/null on a subclass instance. Nearer class wins on name
        // conflict (a redeclaration, even without a default, shadows the parent).
        $seen = [];
        foreach ($decl->properties as $prop) { $seen[$prop->name] = true; }
        $pname = $decl->extends !== [] ? \ltrim($decl->extends[0], '\\') : '';
        $guard = 0;
        while ($pname !== '' && isset($this->classDecls[$pname]) && $guard < 256) {
            $pdecl = $this->classDecls[$pname];
            if ($this->isExternClassName($pname)) {
                // Only the library holds the default VALUES: its filler applies
                // them, this class's and every ancestor's, before our own.
                $defaultStores = \array_merge(
                    $this->externDefaultStores($decl, $pdecl, $pname), $defaultStores);
                break;
            }
            foreach ($pdecl->properties as $pprop) {
                // A redeclared private is a second slot, and it keeps its default.
                $slot = ClassDef::shadowSlot($pname, $pprop->name);
                $shadowed = !$pprop->isStatic && isset($cd->propertyMeta[$slot]);
                if (!$shadowed) {
                    if (isset($seen[$pprop->name])) { continue; }
                    $seen[$pprop->name] = true;
                    $slot = $pprop->name;
                }
                if ($pprop->isStatic) { continue; }
                if ($pprop->default === null) { continue; }
                $pptype = $cd->propertyTypes[$slot] ?? Type::unknown();
                $defaultStores[] = $this->inheritedPropDefaultStore($pprop, $decl->name, $pptype, $slot);
            }
            // …and the defaults the PARENT mixed in from its traits: they live in no ClassDecl
            // property list, so a subclass of a trait-using class left them uninitialised.
            foreach ($this->usedTraitsFlat($pdecl) as $ptraitName) {
                $ptd = $this->traitTable[\ltrim($ptraitName, '\\')] ?? null;
                if ($ptd === null) { continue; }
                foreach ($ptd->properties as $tprop) {
                    $slot = ClassDef::shadowSlot($pname, $tprop->name);
                    $shadowed = !$tprop->isStatic && isset($cd->propertyMeta[$slot]);
                    if (!$shadowed) {
                        if (isset($seen[$tprop->name])) { continue; }
                        $seen[$tprop->name] = true;
                        $slot = $tprop->name;
                    }
                    if ($tprop->isStatic || !$this->traitPropHasDefault($tprop)) { continue; }
                    $tptype = $cd->propertyTypes[$slot] ?? Type::unknown();
                    $defaultStores[] = $this->traitPropDefaultStore($tprop, $decl->name, $tptype, $slot);
                }
            }
            $pname = $pdecl->extends !== [] ? \ltrim($pdecl->extends[0], '\\') : '';
            $guard = $guard + 1;
        }
        // Mixed-in trait property defaults too — the layout merge in
        // buildClassDef gives them a slot, but without these stores a
        // defaulted trait property is never initialized (uninitialized read,
        // e.g. a string slot → SIGSEGV). Field access goes through typed
        // helpers (T5). Class's own property wins.
        $ownPropNames = [];
        foreach ($decl->properties as $prop) { $ownPropNames[$prop->name] = true; }
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $tn = \ltrim($traitName, '\\');
            $td = $this->traitTable[$tn] ?? null;
            if ($td === null) { continue; }
            foreach ($td->properties as $tprop) {
                // Accumulates, so a name an earlier trait already defaulted is
                // not stored twice — one slot must not get two initialisers.
                if (isset($ownPropNames[$tprop->name])) { continue; }
                $ownPropNames[$tprop->name] = true;
                if (!$this->traitPropHasDefault($tprop)) { continue; }
                $tptype = $cd->propertyTypes[$tprop->name] ?? Type::unknown();
                $defaultStores[] = $this->traitPropDefaultStore($tprop, $decl->name, $tptype);
            }
        }
        // Augment with mixed-in trait methods (the class's own method
        // wins on conflict — trait_override). Each trait method is
        // lowered as `Class__method` with $this typed as the class, so
        // `$this->prop` resolves against the class layout.
        // Copy into a fresh vec — `$methods = $decl->methods` would ALIAS
        // the ClassDecl's own methods vec (no COW self-host); the trait
        // append below reallocs an empty vec, freeing the buffer that
        // `$this->classDecls[$class]->methods` still points to → UAF.
        $methods = [];
        foreach ($decl->methods as $m) { $methods[] = $m; }
        // Synthesize a method per property hook: `<prop>` get/set hooks become
        // `__hook_<prop>_get` / `__hook_<prop>_set`, lowered like any method so
        // `$this` / `$value` and the body pass through InferTypes. A get arrow
        // returns the expr; a set arrow stores the expr to the backing slot.
        // Both bodies reference `$this-><prop>` DIRECTLY (EmitLlvm's hook
        // dispatch suppresses re-entry while emitting the property's own hook).
        foreach ($decl->properties as $prop) {
            if ($prop->isStatic || $prop->hooks === []) { continue; }
            foreach ($prop->hooks as $hook) {
                $sp = $prop->span;
                if ($hook->kind === 'get') {
                    $body = $hook->blockBody
                        ?? new \Parser\Ast\Block([\Parser\Ast\Stmt::return_($hook->exprBody, $sp)]);
                    $methods[] = new \Parser\Ast\MethodDecl(
                        '__hook_' . $prop->name . '_get',
                        'public', false, false, false, [],
                        $prop->typeHint, $body, [], $sp,
                    );
                } else {
                    $pname = $hook->paramName ?? 'value';
                    $ptypeHint = $hook->paramType ?? $prop->typeHint;
                    $param = new \Parser\Ast\Param($pname, $ptypeHint, null, false, false, '', false, [], $sp);
                    $body = $hook->blockBody
                        ?? new \Parser\Ast\Block([\Parser\Ast\Stmt::expression(
                            \Parser\Ast\Expr::assign(
                                \Parser\Ast\Expr::propertyAccess(
                                    \Parser\Ast\Expr::variable('this', $sp), $prop->name, false, $sp),
                                $hook->exprBody, $sp),
                            $sp)]);
                    $methods[] = new \Parser\Ast\MethodDecl(
                        '__hook_' . $prop->name . '_set',
                        'public', false, false, false, [$param],
                        null, $body, [], $sp,
                    );
                }
            }
        }
        $ownNames = [];
        foreach ($decl->methods as $m) { $ownNames[$m->name] = true; }
        $excluded = $this->traitExclusions($decl);
        foreach ($this->usedTraitsFlat($decl) as $traitName) {
            $tn = \ltrim($traitName, '\\');
            $td = $this->traitTable[$tn] ?? null;
            if ($td === null) { continue; }
            foreach ($td->methods as $tm) {
                if (isset($excluded[$tn . '::' . $tm->name])) { continue; }
                // FIRST provider wins, and the set now spans nested traits, so
                // this has to remember what earlier ones already gave. php's own
                // rule: a trait's own member overrides the one it mixes in.
                // symfony/cache's ContractsTrait declares `doGet` AND
                // `use CacheTrait`, which declares `doGet` too — emitting both
                // put two definitions of one symbol in the module. The class
                // TABLE never had this bug because `$methodNames` accumulates;
                // here `$ownNames` never grew.
                if (isset($ownNames[$tm->name])) { continue; }
                // an abstract requirement provides nothing: a later trait's body (or the parent's) still counts
                if ($tm->isAbstract) { continue; }
                $ownNames[$tm->name] = true;
                $methods[] = $tm;
            }
        }
        // `m as alias` / `A::m as alias`: emit a renamed copy of the source
        // trait method (a visibility change without an alias is not enforced).
        foreach ($this->effectiveAdaptations($decl) as $a) {
            if ($a->kind !== 'as' || $a->alias === '') { continue; }
            $src = $this->findTraitMethod($this->adaptScope[\spl_object_id($a)] ?? $decl, \ltrim($a->trait, '\\'), $a->method);
            if ($src === null || isset($ownNames[$a->alias])) { continue; }
            $methods[] = new \Parser\Ast\MethodDecl(
                $a->alias, $src->visibility, $src->isStatic, $src->isFinal, $src->isAbstract,
                $src->params, $src->returnType, $src->body, $src->attributes, $src->span,
                $src->returnsByRef, $src->docComment,
                $src->lazyBody === null ? null : clone $src->lazyBody,
                0, $src->countsArgs,
            );
        }
        $isTypeDefDecl = $this->isTypeDef($decl->name);
        $classFile = $module->loweringFile;
        foreach ($methods as $m) {
            try {
                $this->materializeMethodBody($m);
            } catch (\Throwable $e) {
                if ($this->diags === null) { throw $e; }
                $this->recoverLowering($e, 'method ' . $decl->name . '::' . $m->name, $m->span);
                $this->restoreClassScope($decl);
                continue;
            }
            if ($m->body === null) { continue; }
            // A `#[TypeDef]`'s constructor is Zend-only glue: it exists so `new C($x)`
            // builds a real object when `php` runs the same source. The compiler never
            // needs it — `new` lowers to the normaliser (`__invoke`) or, for the bare
            // promoted-property shape, to the argument itself.
            if ($isTypeDefDecl && $m->name === '__construct') { continue; }
            // A trait's method is the trait file's code (php's `__FILE__`, `getFile()`, a trace frame's file)
            $module->loweringFile = $m->span->file !== '' ? $m->span->file : $classFile;
            // Normal copy: late-static scope == the lexical class.
            try {
                $mfn = $this->lowerMethodFn(
                    $decl, $m, $cd, $defaultStores,
                    $decl->name, $decl->name . '__' . $m->name,
                );
            } catch (\Throwable $e) {
                if ($this->diags === null) { throw $e; }
                $this->recoverLowering($e, 'method ' . $decl->name . '::' . $m->name, $m->span);
                $this->restoreClassScope($decl);
                continue;
            }
            $module->addFunction($mfn);
            $module->loweringFile = $classFile;
            $sep = $m->isStatic ? '::' : '->';
            $module->methodDisplay[$decl->name . '__' . $m->name] =
                $decl->name . $sep . $m->name;
            // Methods that reference `static` (`static::class`, `new static`,
            // `static::method()`) bind late: a subclass that inherits this
            // body must see itself as `static`. Queue per-descendant copies.
            if ($this->sawStaticUse) {
                $this->lsbPending[] = new LsbPending($decl, $m, $cd, $defaultStores);
                $mfn->lsbFamily = true;
            }
        }
        // A `#[TypeDef]` is constructed through exactly ONE function — its
        // normaliser `C____invoke(carrier): carrier`. The promoted-property shape
        // declares none, because it needs none, so synthesise the identity. Making
        // the two shapes uniform is not tidiness: `new U8(5)` must produce a value
        // TAGGED `U8`, and lowering it to the bare argument node would hand back a
        // plain `int` — the tag lost, and `$byte->raw()` then resolving against no
        // class at all (`@manticore___raw`). A call carries the callee's declared
        // return type, and that type is the tag. LLVM inlines `ret i64 %value` away.
        if ($isTypeDefDecl && !isset($cd->methodNames['__invoke'])) {
            $carrier = $this->typeDefCarrier($decl->name);
            $module->addFunction(new FunctionDef(
                name: $decl->name . '____invoke',
                params: [new Param(
                    name: 'raw',
                    type: $carrier->stripTypeDef(),
                    byRef: false,
                    variadic: false,
                )],
                returnType: $carrier,
                body: new Block(
                    [new Return_(new LoadLocal('raw', $carrier->stripTypeDef()), $carrier)],
                    Type::void(),
                ),
            ));
        }
        if ($isTypeDefDecl) {
            $rangeFn = $this->typeDefRangeFn($decl->name);
            if ($rangeFn !== null) { $module->addFunction($rangeFn); }
        }
        // The declared property defaults (own, inherited, mixed-in) as their own
        // function, which every allocation runs before any constructor — php
        // builds the object from the class's default property table. Not the
        // ctor's prologue: `parent::__construct()` after the child assigned a
        // parent property reset it, and so did a second `__construct()` call.
        // unserialize and newInstanceWithoutConstructor() skip the constructor
        // body but not the defaults, and get them the same way.
        if ($defaultStores !== []) {
            $copies = [];
            foreach ($defaultStores as $ds) { $copies[] = \Compile\Mir\NodeClone::node($ds); }
            $module->addFunction(new FunctionDef(
                name: $decl->name . '____mc_defaults',
                params: [new Param(
                    name: 'this',
                    type: Type::obj($decl->name),
                    byRef: false,
                    variadic: false,
                )],
                returnType: Type::void(),
                body: new Block($copies, Type::void()),
            ));
        }
    }

    /** Typed read of a method's body (T5). */
    private function materializeMethodBody(\Parser\Ast\MethodDecl $m): void
    {
        if ($m->body === null && $m->lazyBody !== null) {
            $lazy = $m->lazyBody;
            $m->body = \Parser\Parser::materializeLazyBody($lazy);
            $m->lazyBody = null;
        }
    }

    private function methodDeclBody(\Parser\Ast\MethodDecl $m): ?\Parser\Ast\Block
    {
        $this->materializeMethodBody($m);
        return $m->body;
    }

    /** The class that declares constant `$name` along `$className`'s `extends` chain, '' if none. */
    private function findClassConstOwner(string $className, string $name): string
    {
        $decl = $this->classDecls[$className] ?? null;
        if ($decl === null) { return ''; }
        foreach ($decl->consts as $const) {
            if ($const->name === $name) { return $className; }
        }
        foreach ($decl->extends as $parentName) {
            $found = $this->findClassConstOwner(\ltrim($parentName, '\\'), $name);
            if ($found !== '') { return $found; }
        }
        return '';
    }

    /**
     * Resolve `Class::CONST` to its initializer expression, walking the
     * class's own consts, its trait uses, then its parent chain. Null if
     * unknown.
     */
    private function findClassConst(string $className, string $name): ?\Parser\Ast\Expr
    {
        // Class or trait — a trait can declare consts the using class
        // inherits (`self::CONST` inside a mixed-in trait method).
        $decl = $this->classDecls[$className] ?? ($this->traitTable[$className] ?? null);
        if ($decl !== null) {
            foreach ($decl->consts as $const) {
                if ($const->name === $name) { return $const->value; }
            }
            foreach ($decl->uses as $traitName) {
                $tn = \ltrim($traitName, '\\');
                $found = $this->findClassConst($tn, $name);
                if ($found !== null) { return $found; }
            }
            // Every parent: an interface may extend several (`R extends U, V`).
            foreach ($decl->extends as $parentName) {
                $found = $this->findClassConst(\ltrim($parentName, '\\'), $name);
                if ($found !== null) { return $found; }
            }
            // Implemented interfaces (and extended interfaces, via `implements`
            // populated by the parser for interface `extends`) carry consts too.
            foreach ($decl->implements as $ifaceName) {
                $found = $this->findClassConst(\ltrim($ifaceName, '\\'), $name);
                if ($found !== null) { return $found; }
            }
        }
        // `Attribute::TARGET_*` when prelude/attributes.php was NOT injected —
        // src/ compiles without it, and a program may name a target constant
        // without ever reflecting. Same values the prelude declares.
        if ($className === 'Attribute') {
            $v = \Compile\BuiltinAttributes::constValue($name);
            if ($v !== null) {
                return \Parser\Ast\Expr::int($v, new \Parser\Ast\Span(0, 0));
            }
        }
        return null;
    }
}
