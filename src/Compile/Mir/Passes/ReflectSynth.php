<?php

namespace Compile\Mir\Passes;

use Compile\Mir\ClassDef;
use Compile\Mir\PropertyMeta;

/**
 * Reflection Tier-3 — synthesizes the small helper functions that turn a
 * compile-time declaration into a runtime VALUE, or give reflection dynamic
 * access to an object slot, as ordinary PHP source lowered through the normal
 * pipeline (the same trick {@see TrampolineSynth} uses for method invoke).
 *
 * There is no emit-time constant-cell builder, and `ConstFold` cannot reduce an
 * array / nested / float expression to a constant. So instead of emitting
 * property defaults, class-constant values or attribute arguments as static
 * rodata cells, every such value is produced by a synthesized nullary/small
 * function whose body is the ORDINARY lowering of the source expression — array
 * building, enum-case cells, `Class::CONST` inlining, property read/write
 * coercion, named-arg `new` all come for free and stay correct. rmeta stores
 * only a POINTER to the function; a `__mc_refl_call*` builtin does the indirect
 * call.
 *
 * ABI, uniform so one indirect-call signature works per shape:
 *   getter  __mc_pget_<C>__<prop>(i64 recv) -> i64 cell
 *   setter  __mc_pset_<C>__<prop>(i64 recv, i64 val cell) -> void
 * `recv` is the object pointer for an instance property (declared `\C $t`,
 * received untagged) and ignored for a static one (declared `int $t`, body
 * reads `\C::$prop`). Keyed by the DECLARING class — an inherited property
 * reuses the ancestor's accessor (offsets are shared), one per declaration.
 *
 * Every function here returns `mixed` (a cell) so a scalar slot boxes on return
 * — {@see \Compile\Mir\Passes\TrampolineSynth::isSynthReturn} lists these
 * prefixes so the emitter's trampoline-return-boxing + the NarrowReturns skip
 * treat them like a trampoline. An object/array slot rides raw, exactly as an
 * invoke trampoline's object return does.
 */
final class ReflectSynth
{
    /** Backslash-free accessor symbol base, matched on both sides (a PHP
     *  function name cannot contain `\`). `__` separates class from member so a
     *  class `A\B` prop `x` and a class `A` prop `B__x` cannot collide. */
    public static function propAccessor(string $declClass, string $prop, bool $setter): string
    {
        $c = \Compile\SymbolName::ident($declClass);
        return ($setter ? '__mc_pset_' : '__mc_pget_') . $c . '__' . $prop;
    }

    /** The set-hook-bypassing setter of a HOOKED property — what `setRawValue` calls. */
    public static function propRawSetter(string $declClass, string $prop): string
    {
        return '__mc_prraw_' . \Compile\SymbolName::ident($declClass) . '__' . $prop;
    }

    /**
     * The symbol base for one attribute occurrence's factory (Ф4). Keyed by the
     * declaring class + member kind (`c` class / `m` method / `p` property) +
     * member name + the attribute's index — a stable site identity, matched on
     * both the synthesis ({@see \Compile\Mir\Passes\LowerFromAst}) and emission
     * ({@see \Compile\Mir\Passes\EmitLlvmRuntime}) sides.
     */
    public static function attrFn(string $declClass, string $kind, string $member, int $k, bool $new): string
    {
        $c = \Compile\SymbolName::ident($declClass);
        $m = \str_replace('$', '_', \Compile\SymbolName::ident($member));
        return ($new ? '__mc_attr_new_' : '__mc_attr_args_')
             . $c . '__' . $kind . '_' . $m . '_' . (string)$k;
    }

    /**
     * One parameter's DEFAULT-VALUE factory: `__mc_pdef_<C>__<method>_<pos>()`
     * → the default expression, evaluated in the declaring class's scope.
     *
     * A default is an EXPRESSION, not a constant — `= []`, `= self::MODE`,
     * `= new Foo` are all legal — so the row cannot hold the value itself. A
     * synthesized nullary function can hold anything, and the reader calls it
     * exactly as `getConstants()` calls its own factory. Matched on the
     * synthesis ({@see \Compile\Mir\Passes\LowerFromAst}) and emission
     * ({@see \Compile\Mir\Passes\EmitLlvmRuntime}) sides.
     */
    public static function paramDefaultFn(string $declClass, string $method, int $pos): string
    {
        $c = \Compile\SymbolName::ident($declClass);
        $m = \str_replace('$', '_', \Compile\SymbolName::ident($method));
        return '__mc_pdef_' . $c . '__' . $m . '_' . (string)$pos;
    }

    /** The class-constants factory symbol (Ф5): `__mc_consts_<C>()` → assoc
     *  `name => value`. Matched on the synthesis + emission sides. */
    public static function constsFn(string $class): string
    {
        return '__mc_consts_' . \Compile\SymbolName::ident($class);
    }

    /** The docblock / start-line factory symbol: `__mc_cdoc_<C>()` → see LowerFromAst::synthDocFactories. */
    public static function docFn(string $class): string
    {
        return '__mc_cdoc_' . \Compile\SymbolName::ident($class);
    }

    /** The declaring-file factory symbol: `__mc_cfile_<C>()` → the path string. */
    public static function fileFn(string $class): string
    {
        return '__mc_cfile_' . \Compile\SymbolName::ident($class);
    }

    /** The interface-names factory symbol (Ф5): `__mc_ifaces_<C>()` → string[]. */
    public static function ifacesFn(string $class): string
    {
        return '__mc_ifaces_' . \Compile\SymbolName::ident($class);
    }

    /**
     * PHP source (no `<?php`) for everything this class contributes: an
     * accessor pair per OWN (declared here) property. '' when it contributes
     * none.
     */
    public static function sourceFor(ClassDef $cls): string
    {
        if ($cls->isStruct) { return ''; }
        // A prelude class has no accessors, except the throwables: libraries hydrate them through
        // reflection (symfony/polyfill-deepclone sets message, code, previous, line, file, trace).
        $throwable = $cls->isPreludeClass && ($cls->name === 'Exception' || $cls->name === 'Error');
        if ($cls->isPreludeClass && !$throwable) { return ''; }
        $out = '';
        foreach ($cls->propertyMeta as $pn => $pm) {
            if ($pm->declaringClass !== '' && $pm->declaringClass !== $cls->name) { continue; }
            $out .= self::accessorPair($cls->name, $pm, ($cls->propHooks[$pm->name]['set'] ?? '') !== '');
        }
        return $out;
    }

    /** getter + setter for one property. */
    private static function accessorPair(string $class, PropertyMeta $pm, bool $setHooked): string
    {
        $fqn = '\\' . \ltrim($class, '\\');
        $get = self::propAccessor($class, $pm->name, false);
        $set = self::propAccessor($class, $pm->name, true);
        if ($pm->isStatic) {
            $read = $fqn . '::$' . $pm->name;
            $recv = 'int $t';
        } else {
            $read = '$t->' . $pm->name;
            $recv = $fqn . ' $t';
        }
        // An instance a readonly slot was never written on reads as uninitialized: its one
        // write is recorded in the init map, whatever the constructor would have done.
        $guarded = $pm->isReadonly && !$pm->isStatic;
        $uninit = $guarded
            ? "  if (!\\__mir_prop_inited(\$t, '" . $pm->name . "')) { throw new \\Error('Typed property " . \addslashes(\ltrim($class, '\\')) . '::$' . $pm->name . " must not be accessed before initialization'); }\n"
            : '';
        // So does a typed static no store has reached. Its slot starts as null, which only a type
        // that refuses null can tell from a written value. Native stores `[]` as null too, so an
        // `array` stays readable there.
        $hint = \strtolower($pm->typeHint);
        if ($pm->isStatic && !$pm->hasDefault && !$pm->allowsNull() && $hint !== 'mixed'
            && !($hint === 'array' && \Manticore\CompileArgs::$backend === 'native')) {
            $uninit = '  if (!isset(' . $read . ")) { throw new \\Error('Typed static property " . \addslashes(\ltrim($class, '\\')) . '::$' . $pm->name . " must not be accessed before initialization'); }\n";
        }
        $out = 'function ' . $get . '(' . $recv . "): mixed {\n" . $uninit . '  return ' . $read . ";\n}\n";
        // Reflection writes a readonly slot from the declaring scope: once, as php does.
        if ($guarded) {
            $out .= 'function ' . $set . '(' . $recv . ", mixed \$v): void {\n"
                . "  if (\\__mir_prop_inited(\$t, '" . $pm->name . "')) { throw new \\Error('Cannot modify readonly property " . \addslashes(\ltrim($class, '\\')) . '::$' . $pm->name . "'); }\n"
                . "  \\__mc_raw_prop_store(\$t, '" . $pm->name . "', \$v);\n}\n";
        }
        if (!$pm->isReadonly) {
            $out .= 'function ' . $set . '(' . $recv . ", mixed \$v): void {\n  " . $read . " = \$v;\n}\n";
            if ($setHooked && !$pm->isStatic) {
                $out .= 'function ' . self::propRawSetter($class, $pm->name) . '(' . $recv
                      . ", mixed \$v): void {\n  \\__mc_raw_prop_store(\$t, '" . $pm->name . "', \$v);\n}\n";
            }
        }
        return $out;
    }
}
