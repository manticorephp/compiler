<?php

namespace Compile\Mir;

/**
 * Bags for classes that take a dynamic-property store (php 8.2 deprecates it, still creates the property): every
 * class a `store_property` writes an undeclared, non-magic name into gets a dynamic-property bag, the whole class
 * family at ONE offset. Shared by both backends (EmitLlvm, the native Program), so a class has one layout.
 */
final class DynPropBags
{
    public static function grant(Module $module): void
    {
        if (!\Compile\Debug::$dynPropBag) { return; }
        $classes = $module->classes;
        $want = [];
        foreach ($module->functions as $fn) {
            self::scan($classes, $fn->body, $want);
        }
        if ($want === [] || $module->isLibraryModule) { return; }
        // ⚠ The bag sits at the END of a class's own layout, which is the MIDDLE
        // of every subclass's — a base-typed pointer writing it would land in a
        // property the child declares. Granting one to `Compile\Mir\Node` (the
        // compiler's own base node) built a compiler that SIGSEGVed on hello
        // world. So the whole HIERARCHY takes the bag together, at ONE offset:
        // the deepest layoutEnd in it, which every member then agrees on.
        //
        // A library module is skipped outright: its class layouts go into a
        // `.sig` that other modules compile against, and this offset is not in
        // it.
        foreach ($want as $root => $ignored) {
            $family = [];
            foreach ($classes as $name => $cd) {
                $cur = $name;
                $guard = 0;
                while ($cur !== '' && $guard < 256) {
                    if ($cur === $root) { $family[$name] = $cd; break; }
                    $cur = isset($classes[$cur]) ? ($classes[$cur]->parent ?? '') : '';
                    $guard = $guard + 1;
                }
            }
            // Someone in the family already has a bag (an inherited
            // #[AllowDynamicProperties]): its layout is already published to the
            // rest of this module, so leave the family exactly as it is.
            $taken = false;
            foreach ($family as $cd) {
                if ($cd->usesBag()) { $taken = true; }
            }
            if ($taken || $family === []) { continue; }
            $off = 0;
            foreach ($family as $cd) {
                $end = $cd->instanceSize();   // no bag yet, so this IS layoutEnd
                if ($end > $off) { $off = $end; }
            }
            if (\getenv('MANTICORE_BAG_TRACE') !== false) {
                \error_log('BAG-GRANT ' . $root . ' family=' . (string)\count($family)
                    . ' offset=' . (string)$off);
            }
            foreach ($family as $cd) {
                $cd->bagOffsetFixed = $off;
                $cd->hasBag = true;
            }
        }
    }

    /**
     * Does a SUBCLASS of `$cls` declare `$prop`?
     *
     * Then the store is not a dynamic property at all — it is a write through
     * an imprecise static type (`$node->name = …` where `$node` is typed as the
     * base `Compile\Mir\Node` and is really a `LoadLocal`). Routing that into a
     * bag would hide the value from every read through the concrete class, and
     * it is what first proposed a bag for the compiler's own node hierarchy.
     * @param array<string, ClassDef> $classes
     */
    private static function subclassDeclares(array $classes, string $cls, string $prop): bool
    {
        foreach ($classes as $name => $other) {
            if ($name === $cls) { continue; }
            if ($other->propertyOffset($prop) === -1) { continue; }
            $cur = $other->parent ?? '';
            $guard = 0;
            while ($cur !== '' && $guard < 256) {
                if ($cur === $cls) { return true; }
                $cur = isset($classes[$cur]) ? ($classes[$cur]->parent ?? '') : '';
                $guard = $guard + 1;
            }
        }
        return false;
    }

    /** The class whose body `$cls`'s `$method` runs ('' = none). @param array<string, ClassDef> $classes */
    private static function holder(array $classes, string $cls, string $method): string
    {
        $c = $cls;
        while ($c !== '' && isset($classes[$c])) {
            if (isset($classes[$c]->methodNames[$method])) { return $c; }
            $c = $classes[$c]->parent;
        }
        return '';
    }

    /**
     * A class that defines `__set` is NOT a dynamic-property case: php routes
     * the undeclared store to the magic method, and giving it a bag made
     * `__get`/`__set` stop firing (magic_get_set, magic_isset_unset_erased,
     * magic_get_erased_receiver).
     * @param array<string, ClassDef> $classes
     * @param array<string,bool> $want classes seen taking an undeclared store
     */
    private static function scan(array $classes, Node $n, array &$want): void
    {
        // `$o->{'3'} = …`: a literal name that is not an identifier stays a dynamic-name store
        $prop = null;
        $obj = null;
        if ($n instanceof StoreProperty) {
            $prop = $n->property;
            $obj = $n->object;
        } elseif ($n instanceof StoreDynProp_ && $n->name instanceof StringConst) {
            $prop = $n->name->value;
            $obj = $n->object;
        }
        if ($prop !== null && $obj !== null) {
            $cls = $obj->type->class ?? '';
            if ($cls !== '' && isset($classes[$cls])) {
                $cd = $classes[$cls];
                if (!$cd->isStruct && !$cd->isExternClass && !$cd->isPreludeClass
                    && !$cd->usesBag() && $cd->propertyOffset($prop) === -1
                    && !self::subclassDeclares($classes, $cls, $prop)
                    && self::holder($classes, $cls, '__set') === '') {
                    $want[$cls] = true;
                }
            }
        }
        foreach (Walk::children($n) as $c) {
            self::scan($classes, $c, $want);
        }
    }
}
