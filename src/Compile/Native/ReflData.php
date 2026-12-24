<?php

namespace Compile\Native;

use Compile\BuiltinAttributes;
use Compile\MemoryAbi;
use Compile\Mir\ClassDef;
use Compile\Mir\MethodMeta;
use Compile\Mir\Module;
use Compile\Mir\Passes\ReflectSynth;
use Compile\Mir\Passes\TrampolineSynth;

/**
 * Reflection metadata for a native program: the LLVM path's records (`MemoryAbi::RMETA_*`, built by
 * `EmitLlvmRuntime`'s rmeta*Table / attrTableFor / fnMetaRuntime), same bytes and field meaning, written as
 * pointer data with relocations. Two differences, both behind the `__mc_refl_*` builtins: the registry is one
 * static table `nrt_refl_tab` of `{rmeta, lower-cased name}` pairs (no startup constructors), and the free-function
 * rows sit in `nrt_refl_fns` the same way. Emitted only when a reachable function calls a `__mc_refl_*` builtin.
 */
final class ReflData
{
    public const TAB = 'nrt_refl_tab';
    public const TAB_N = 'nrt_refl_n';
    public const FNS = 'nrt_refl_fns';
    public const FNS_N = 'nrt_refl_fn_n';
    /** function_exists of a runtime name: `{0, lower-cased name}` rows of Module::$knownFnNames, strcmp-sorted */
    public const NAMES = 'nrt_fn_names';
    public const NAMES_N = 'nrt_fn_names_n';

    /** @var array<string, string> symbol → bytes */
    public array $data = [];
    /** @var array<string, array<int, string>> symbol → offset → target symbol (the addend sits in the bytes) */
    public array $relocs = [];
    /** @var array<string, string> class name → its rmeta symbol (descriptor field) */
    public array $rmetaOf = [];

    /** @var callable(string): string */
    private $fnSym;
    private int $n = 0;
    /** @var callable(string): string */
    private $strSym;

    /** @var array<string, bool> the user code's string literals, lower-cased, past a leading `\` (MirFixups) */
    public static array $lits = [];

    /**
     * The builtin that reads a record's function field → the family of functions that field names. A family is
     * rooted only once its reader is reached ({@see Lower::walk}): `new ReflectionClass('C')->getName()` compiles
     * no trampoline, accessor or factory; `newInstance` roots the constructor trampolines, `invoke` the method
     * ones, `getValue` the accessors, `getDefaultValue` the parameter defaults, `getAttributes()[i]->newInstance()`
     * the attribute factories. A field whose family is never reached stays 0 (its reader never runs).
     */
    public const FAMILY = ['__mc_refl_ctor' => 'ctor', '__mc_refl_row_tramp' => 'tramp', '__mc_refl_param_deffn' => 'pdef',
        '__mc_refl_attr_args' => 'attr', '__mc_refl_attr_new' => 'attr', '__mc_refl_consts_fn' => 'consts',
        '__mc_refl_ifaces_fn' => 'ifaces', '__mc_refl_file_fn' => 'file', '__mc_refl_doc_fn' => 'doc',
        '__mc_refl_prop_getter' => 'props', '__mc_refl_prop_setter' => 'props'];

    /**
     * The functions of family `$fam` ({@see FAMILY}) the records point at, as module function names: the walk adds
     * them to the reachable set.
     * @return string[]
     */
    public static function roots(Module $m, string $fam): array
    {
        $out = [];
        $has = [];
        foreach ($m->functions as $fd) {
            $has[$fd->name] = true;
        }
        $add = function (string $f) use (&$out, $has): void {
            if (isset($has[$f])) {
                $out[] = $f;
            }
        };
        $attr = $fam === 'attr';
        $pdef = $fam === 'pdef';
        foreach ($m->classes as $cls) {
            if (!$cls->isStruct && !self::rooted($m, $cls) && $m->reflectAll && !$cls->isAbstract && isset(self::$lits[\strtolower($cls->name)])) {
                // a prelude / stdlib class reached only through a computed name (`new $c`, newInstanceArgs) that user
                // code spells as a string: its record builds it by the constructor trampoline; its methods and
                // accessors stay unrooted. ponytail: a name never spelled (built at run time) stays not invokable.
                if ($fam === 'ctor') {
                    $add(TrampolineSynth::symBase($cls->name, '__construct'));
                }
                continue;
            }
            if ($cls->isStruct || !self::rooted($m, $cls) || $cls->name === 'Ffi\\Ptr') {
                // (`Ffi\Ptr` is an address word natively, no object: nothing to reflect)
                continue;
            }
            foreach ($cls->methodMeta as $mn => $mm) {
                $decl = $mm->declaringClass !== '' ? $mm->declaringClass : $cls->name;
                if ($fam === 'tramp' && TrampolineSynth::reflectable($mm)) {
                    $add(TrampolineSynth::symBase($decl, $mn === '__construct' ? TrampolineSynth::CTOR_CALL : (string)$mn));
                }
                if ($pdef) {
                    foreach ($mm->params as $pi => $_) {
                        $add(ReflectSynth::paramDefaultFn($decl, $mm->name, (int)$pi));
                    }
                }
                if ($attr) {
                    self::attrRoots($mm->attributes, $decl, 'm', (string)$mn, $add);
                    foreach ($mm->params as $pi => $pm) {
                        self::attrRoots($pm->attributes, $decl, 'a', $mm->name . '_' . (string)$pi, $add);
                    }
                }
            }
            if ($fam === 'props' || $attr) {
                foreach ($cls->propertyMeta as $pn => $pm) {
                    $decl = $pm->declaringClass !== '' ? $pm->declaringClass : $cls->name;
                    if (!$attr) {
                        $add(ReflectSynth::propAccessor($decl, $pm->name, false));
                        $add(ReflectSynth::propAccessor($decl, $pm->name, true));
                        $add(ReflectSynth::propRawSetter($decl, $pm->name));
                    } else {
                        self::attrRoots($pm->attributes, $decl, 'p', $pm->name, $add);
                    }
                }
            }
            if ($attr) {
                foreach ($cls->constAttributes as $cn => $names) {
                    self::attrRoots($names, $cls->name, 'k', (string)$cn, $add);
                }
                self::attrRoots($cls->attributes, $cls->name, 'c', '', $add);
            }
            $add(match ($fam) {
                'ctor' => TrampolineSynth::symBase($cls->name, '__construct'),
                'consts' => ReflectSynth::constsFn($cls->name),
                'ifaces' => ReflectSynth::ifacesFn($cls->name),
                'file' => ReflectSynth::fileFn($cls->name),
                'doc' => ReflectSynth::docFn($cls->name),
                default => '',
            });
        }
        if ($fam === 'ifaces') {
            foreach ($m->enums as $ename => $_) {
                // an enum's UnitEnum / BackedEnum (LowerFromAst::orderedInterfaceNames): is_a / class_implements of its name
                $add(ReflectSynth::ifacesFn((string)$ename));
            }
        }
        foreach ($m->interfaceNames as $iname => $_) {
            if (self::wants($m, (string)$iname)) {
                if ($fam === 'ifaces') {
                    $add(ReflectSynth::ifacesFn((string)$iname));
                }
                // a user interface method's parameter defaults (ReflectionParameter::getDefaultValue on `I::f`); a prelude
                // interface's would pull the classes their constants name into every reflect-all program
                foreach (!$pdef || isset($m->internalInterfaceNames[$iname]) ? [] : ($m->interfaceMethods[$iname] ?? []) as $mm) {
                    foreach ($mm->params as $pi => $_) {
                        $add(ReflectSynth::paramDefaultFn((string)$iname, $mm->name, (int)$pi));
                    }
                }
            }
        }
        if ($fam === 'tramp' || $pdef) {
            $body = [];
            foreach ($m->functions as $fd) {
                if (!$fd->isExtern) {
                    $body[$fd->name] = true;
                }
            }
            foreach ($m->reflFnMeta as $fn => $mm) {
                if (!isset($body[(string)$fn])) {
                    // a function only the stdlib `.sig` declares: its trampoline would reach no body (the row stays)
                    continue;
                }
                if ($pdef) {
                    foreach ($mm->params as $pi => $_) {
                        $add(ReflectSynth::paramDefaultFn('', $mm->name, (int)$pi));
                    }
                } else {
                    $add(TrampolineSynth::fnTrampBase((string)$fn));
                }
            }
        }
        foreach ($m->reflClosureMeta as $mm) {
            // a reflected closure's row ({@see closureRow}): its parameters' default and attribute factories
            foreach ($mm->params as $pi => $pm) {
                if ($pdef) {
                    $add(ReflectSynth::paramDefaultFn($mm->declaringClass, $mm->name, (int)$pi));
                }
                if ($attr) {
                    self::attrRoots($pm->attributes, $mm->declaringClass, 'a', $mm->name . '_' . (string)$pi, $add);
                }
            }
        }
        return $out;
    }
    /** @param string[] $names @param callable(string): void $add */
    private static function attrRoots(array $names, string $decl, string $kind, string $member, callable $add): void
    {
        foreach ($names as $k => $_) {
            $add(ReflectSynth::attrFn($decl, $kind, $member, (int)$k, false));
            $add(ReflectSynth::attrFn($decl, $kind, $member, (int)$k, true));
        }
    }

    /**
     * Are `$cls`'s functions compiled for reflection? A program class it wants, and a prelude class only when the
     * program names it (ReflectAnalysis), not through "reflect everything": that would compile every prelude class's
     * trampolines. ponytail: a prelude class reached only by a computed name has records without trampolines or
     * accessors (invoke / newInstance / getValue answer "not invokable"); root it when a program needs that.
     */
    private static function rooted(Module $m, ClassDef $cls): bool
    {
        $internal = $cls->isPreludeClass || $cls->isInternal || $cls->isExternClass || isset(StdlibSource::$internal['c:' . \strtolower($cls->name)]);
        return $internal ? isset($m->reflectNames[$cls->name]) : self::wants($m, $cls->name);
    }

    /** {@see \Compile\Mir\Passes\EmitLlvmRuntime::reflectWants} */
    public static function wants(Module $m, string $name): bool
    {
        return $m->reflectAll || isset($m->reflectNames[$name]);
    }

    /**
     * @param callable(string): string $fnSym the code symbol a record names for module function `f` ('' = not compiled:
     *        the field stays 0); a function whose result is not a cell gets a boxing wrapper there
     * @param callable(string): string $strSym an immortal string literal's data symbol
     */
    public function __construct(private Module $m, callable $fnSym, callable $strSym)
    {
        $this->fnSym = $fnSym;
        $this->strSym = $strSym;
    }

    /** The function pointer word of module function `$f` ('' = absent: the field stays 0). */
    private function fn(string $f): string
    {
        return ($this->fnSym)($f);
    }

    /**
     * A record under a fresh symbol. Every word is a pair (one shape, for the self-hosted compiler's typed arrays):
     * `['i', decimal]` an integer, `['s', text]` a string literal's bytes, `['d', symbol]` a data / code address ('' = 0).
     * @param array<int, string[]> $words
     */
    private function rec(string $prefix, array $words): string
    {
        $sym = 'nrt_rm' . $prefix . '_' . (string)$this->n++;
        $bytes = '';
        $rel = [];
        foreach ($words as $i => $w) {
            $kind = $w[0];
            $v = $w[1];
            if ($kind === 'i') {
                $bytes .= \pack('P', (int)$v);
            } elseif ($kind === 's') {
                $bytes .= \pack('P', MemoryAbi::STRING_HEADER_SIZE);
                $rel[8 * $i] = ($this->strSym)($v);
            } elseif ($v === '') {
                $bytes .= \pack('P', 0);
            } else {
                $bytes .= \pack('P', 0);
                $rel[8 * $i] = $v;
            }
        }
        $this->data[$sym] = $bytes;
        if ($rel !== []) {
            $this->relocs[$sym] = $rel;
        }
        return $sym;
    }

    /** Several records of equal size laid end to end (a table): rows of word lists. @param array<int, array<int, string[]>> $rows */
    private function table(string $prefix, array $rows): string
    {
        if ($rows === []) {
            return '';
        }
        $flat = [];
        foreach ($rows as $r) {
            foreach ($r as $w) {
                $flat[] = $w;
            }
        }
        return $this->rec($prefix, $flat);
    }

    /** @return string[] */
    private static function d(string $sym): array
    {
        return ['d', $sym];
    }

    /** @return string[] */
    private static function i(int $v): array
    {
        return ['i', (string)$v];
    }

    /** Emit every record; the registry lists the classes (and name-only entries) in module order. */
    public function emit(): void
    {
        /** @var array<int, array<int, string[]>> $tab */
        $tab = [];
        $seen = [];
        foreach ($this->m->classes as $cls) {
            if ($cls->isStruct || !self::wants($this->m, $cls->name)) {
                continue;
            }
            $sym = $this->classRecord($cls);
            $this->rmetaOf[$cls->name] = $sym;
            $tab[] = [self::d($sym), ['s', \strtolower($cls->display())]];
            $seen[$cls->name] = true;
        }
        foreach ($this->m->enums as $ename => $_) {
            if (!isset($this->m->classes[$ename])) {
                $this->nameOnly((string)$ename, MemoryAbi::RMETA_FLAG_ENUM | ($this->m->enums[$ename]->backing !== '' ? MemoryAbi::RMETA_FLAG_BACKED : 0), $tab, $seen);
            }
        }
        foreach ($this->m->interfaceNames as $iname => $_) {
            $this->nameOnly((string)$iname, MemoryAbi::RMETA_FLAG_INTERFACE
                | (isset($this->m->internalInterfaceNames[$iname]) ? MemoryAbi::RMETA_FLAG_INTERNAL : 0), $tab, $seen);
        }
        foreach ($this->m->traitNames as $tname => $_) {
            $this->nameOnly((string)$tname, MemoryAbi::RMETA_FLAG_TRAIT, $tab, $seen);
        }
        $this->data[self::TAB_N] = \pack('P', \count($tab));
        $this->publish(self::TAB, $tab);
        $fns = [];
        foreach ($this->m->reflFnMeta as $fn => $mm) {
            $pp = $this->paramTable($mm, '');
            $tramp = $this->fn(TrampolineSynth::fnTrampBase((string)$fn));
            $row = $this->rec('f', $this->row((string)$fn, self::deprecated($mm), $tramp, self::arity($mm), \count($mm->params), $pp,
                0, '', $mm->returnType, null));
            $fns[] = [self::d($row), ['s', \strtolower((string)$fn)]];
        }
        $this->data[self::FNS_N] = \pack('P', \count($fns));
        $this->publish(self::FNS, $fns);
        /** @var array<string, bool> $lc */
        $lc = [];
        foreach ($this->m->knownFnNames as $kn) {
            $lc[\strtolower(\ltrim($kn, '\\'))] = true;
        }
        $names = \array_keys($lc);
        \usort($names, fn(string $x, string $y): int => \strcmp($x, $y));
        $rows = [];
        foreach ($names as $kn) {
            $rows[] = [['i', '0'], ['s', (string)$kn]];
        }
        $this->data[self::NAMES_N] = \pack('P', \count($rows));
        $this->publish(self::NAMES, $rows);
    }

    /**
     * The row of closure function `$fn` (ReflectionFunction of a closure): `{closure}`, its parameters, and the capture
     * table `[count, {name, kind}…]` with the native capture kind codes `__mc_refl_clo_cap` reads back
     * ({@see LowerClosures::cloCap}). '' when the module keeps no metadata for it.
     * @param string[] $names @param int[] $kinds
     */
    public function closureRow(string $fn, array $names, array $kinds): string
    {
        $mm = $this->m->reflClosureMeta[$fn] ?? null;
        if ($mm === null) {
            return '';
        }
        $caps = '';
        if ($names !== []) {
            $w = [self::i(\count($names))];
            foreach ($names as $i => $cn) {
                $w[] = ['s', $cn];
                $w[] = self::i($kinds[$i] ?? 0);
            }
            $caps = $this->rec('k', $w);
        }
        return $this->rec('f', $this->row('{closure}', self::deprecated($mm), '', self::arity($mm), \count($mm->params), $this->paramTable($mm, ''),
            0, '', $mm->returnType, null, $caps));
    }

    /** @param array<int, array<int, string[]>> $rows */
    private function publish(string $sym, array $rows): void
    {
        if ($rows === []) {
            $this->data[$sym] = \pack('P', 0);
            return;
        }
        $t = $this->table('t', $rows);
        $this->data[$sym] = $this->data[$t];
        $this->relocs[$sym] = $this->relocs[$t] ?? [];
        unset($this->data[$t], $this->relocs[$t]);
    }

    /** @param array<int, array<int, string[]>> $tab @param array<string, bool> $seen */
    private function nameOnly(string $name, int $flags, array &$tab, array &$seen): void
    {
        if (isset($seen[$name]) || !self::wants($this->m, $name)) {
            return;
        }
        $seen[$name] = true;
        $nm = 0;
        $mt = isset($this->m->interfaceMethods[$name]) ? $this->methodRows($this->m->interfaceMethods[$name], $name, null, $nm) : '';
        $sym = $this->rec('c', $this->rmetaWords($name, $flags, 0, null, $nm, $mt, 0, '', '', 0, '', '',
            $this->fn(ReflectSynth::ifacesFn($name)), '', '', 0, ''));
        $tab[] = [self::d($sym), ['s', \strtolower($name)]];
    }

    /** The RMETA record's words in {@see MemoryAbi} order. @return array<int, string[]> */
    private function rmetaWords(string $name, int $flags, int $parentId, ?string $parentName, int $nm, string $mt, int $np, string $pt,
        string $ctor, int $na, string $at, string $consts, string $ifaces, string $file, string $doc, int $nk, string $kt): array
    {
        $w = \array_fill(0, \intdiv(MemoryAbi::RMETA_SIZE, 8), self::i(0));
        $w[MemoryAbi::RMETA_NAME_OFFSET >> 3] = ['s', $name];
        $w[MemoryAbi::RMETA_FLAGS_OFFSET >> 3] = self::i($flags);
        $w[MemoryAbi::RMETA_PARENT_ID_OFFSET >> 3] = self::i($parentId);
        $w[MemoryAbi::RMETA_PARENT_NAME_OFFSET >> 3] = $parentName === null ? self::i(0) : ['s', $parentName];
        $w[MemoryAbi::RMETA_NMETHODS_OFFSET >> 3] = self::i($nm);
        $w[MemoryAbi::RMETA_METHODS_OFFSET >> 3] = self::d($mt);
        $w[MemoryAbi::RMETA_NPROPS_OFFSET >> 3] = self::i($np);
        $w[MemoryAbi::RMETA_PROPS_OFFSET >> 3] = self::d($pt);
        $w[MemoryAbi::RMETA_CTOR_TRAMP_OFFSET >> 3] = self::d($ctor);
        $w[MemoryAbi::RMETA_NATTRS_OFFSET >> 3] = self::i($na);
        $w[MemoryAbi::RMETA_ATTRS_OFFSET >> 3] = self::d($at);
        $w[MemoryAbi::RMETA_CONSTS_FN_OFFSET >> 3] = self::d($consts);
        $w[MemoryAbi::RMETA_IFACES_FN_OFFSET >> 3] = self::d($ifaces);
        $w[MemoryAbi::RMETA_FILE_FN_OFFSET >> 3] = self::d($file);
        $w[MemoryAbi::RMETA_DOC_FN_OFFSET >> 3] = self::d($doc);
        $w[MemoryAbi::RMETA_NCONSTS_OFFSET >> 3] = self::i($nk);
        $w[MemoryAbi::RMETA_CONSTS_OFFSET >> 3] = self::d($kt);
        return $w;
    }

    /** One class's RMETA record ({@see \Compile\Mir\Passes\EmitLlvmRuntime}'s descriptor loop). */
    private function classRecord(ClassDef $cls): string
    {
        $flags = 0;
        if ($cls->isFinal) { $flags |= MemoryAbi::RMETA_FLAG_FINAL; }
        if ($cls->isAbstract) { $flags |= MemoryAbi::RMETA_FLAG_ABSTRACT; }
        if ($cls->isInternal || isset(StdlibSource::$internal['c:' . \strtolower($cls->name)])) {
            // (a class the stdlib source declares: `stdClass`, which the LLVM path takes from the stdlib `.sig`)
            $flags |= MemoryAbi::RMETA_FLAG_INTERNAL;
        }
        if (isset($this->m->enums[$cls->name])) { $flags |= MemoryAbi::RMETA_FLAG_ENUM | ($this->m->enums[$cls->name]->backing !== '' ? MemoryAbi::RMETA_FLAG_BACKED : 0); }
        $classes = $this->m->classes;
        $pcd = ($cls->parent !== '' && isset($classes[$cls->parent])) ? $classes[$cls->parent] : null;
        $hops = 0;
        while ($pcd !== null && $pcd->display() === $cls->display() && $hops < 8) {
            $pcd = ($pcd->parent !== '' && isset($classes[$pcd->parent])) ? $classes[$pcd->parent] : null;
            $hops++;
        }
        $parentId = 0;
        $parentName = null;
        if ($pcd !== null && $pcd->display() !== $cls->display()) {
            $parentId = $pcd->classId;
            $parentName = $pcd->display();
        }
        $nm = 0;
        $np = 0;
        $na = 0;
        $nk = 0;
        $mt = $this->methodRows($cls->methodMeta, $cls->name, $cls, $nm);
        $pt = $this->propRows($cls, $np);
        $at = $this->attrTable($cls->attributes, $cls->name, 'c', '', $na);
        $kt = $this->constRows($cls, $nk);
        return $this->rec('c', $this->rmetaWords($cls->display(), $flags, $parentId, $parentName, $nm, $mt, $np, $pt,
            $this->fn(TrampolineSynth::symBase($cls->name, '__construct')), $na, $at,
            $this->fn(ReflectSynth::constsFn($cls->name)), $this->fn(ReflectSynth::ifacesFn($cls->name)),
            $this->fn(ReflectSynth::fileFn($cls->name)), $this->fn(ReflectSynth::docFn($cls->name)), $nk, $kt));
    }

    /** A row's words (`RMETA_ROW_*`). @return array<int, string[]> */
    private function row(string $name, int $flags, string $tramp, int $arity, int $nparams, string $params, int $nattrs, string $attrs,
        ?string $ret, ?string $decl, string $caps = ''): array
    {
        return [['s', $name], self::i($flags), self::d($tramp), self::i($arity), self::i($nparams), self::d($params), self::i($nattrs),
            self::d($attrs), $ret === null ? self::i(0) : ['s', $ret], $decl === null ? self::i(0) : ['s', $decl], self::d($caps)];
    }

    /** @param array<string, MethodMeta> $methodMeta */
    private function methodRows(array $methodMeta, string $clsName, ?ClassDef $cls, int &$n): string
    {
        $rows = [];
        foreach ($methodMeta as $mn => $mm) {
            $mdecl = $mm->declaringClass !== '' ? $mm->declaringClass : $clsName;
            $pp = $this->paramTable($mm, $clsName);
            $na = 0;
            $at = $this->attrTable($mm->attributes, $mdecl, 'm', (string)$mn, $na);
            $tramp = '';
            if ($cls !== null && TrampolineSynth::reflectable($mm)) {
                $tramp = $this->fn(TrampolineSynth::symBase($mdecl, $mn === '__construct' ? TrampolineSynth::CTOR_CALL : (string)$mn));
            }
            $rows[] = $this->row((string)$mn, self::memberFlags($mm->visibility, $mm->isStatic, $mm->isAbstract, $mm->isFinal, false)
                | self::deprecated($mm), $tramp, self::arity($mm), \count($mm->params), $pp, $na, $at, $mm->returnType, $mdecl);
        }
        $n = \count($rows);
        return $this->table('m', $rows);
    }

    /** A method's parameter table ({@see MemoryAbi::RMETA_PARAM_SIZE} entries); '' when it has none. */
    private function paramTable(MethodMeta $mm, string $ownerClass): string
    {
        $rows = [];
        foreach ($mm->params as $pi => $pm) {
            $hint = $pm->typeHint;
            if ($hint !== '' && $hint[0] === '?') { $hint = \substr($hint, 1); }
            $f = 0;
            if ($pm->hasDefault) { $f |= MemoryAbi::RMETA_PARAM_HAS_DEFAULT; }
            if ($pm->allowsNull()) { $f |= MemoryAbi::RMETA_PARAM_ALLOWS_NULL; }
            if ($pm->variadic) { $f |= MemoryAbi::RMETA_PARAM_VARIADIC; }
            if ($pm->promoted !== '') { $f |= MemoryAbi::RMETA_PARAM_PROMOTED; }
            if ($pm->byRef) { $f |= MemoryAbi::RMETA_PARAM_BYREF; }
            if ($pm->typeHint !== '') { $f |= MemoryAbi::RMETA_PARAM_HAS_TYPE; }
            $pdecl = $mm->declaringClass !== '' ? $mm->declaringClass : $ownerClass;
            $na = 0;
            $at = $this->attrTable($pm->attributes, $pdecl, 'a', $mm->name . '_' . (string)$pi, $na);
            $rows[] = [['s', $pm->name], $pm->typeHint !== '' ? ['s', $hint] : self::i(0), self::i($f), self::d($at), self::i($na),
                self::d($this->fn(ReflectSynth::paramDefaultFn($pdecl, $mm->name, (int)$pi))), ['s', $pm->docComment]];
        }
        return $this->table('p', $rows);
    }

    private function propRows(ClassDef $cls, int &$n): string
    {
        $rows = [];
        foreach ($cls->propertyMeta as $pn => $pm) {
            if ($pn !== $pm->name) { continue; }
            if (($pn === 'traceNames' || $pn === 'traceLines' || $pn === 'traceFiles' || $pn === 'traceArgs')
                && \in_array($pm->declaringClass !== '' ? $pm->declaringClass : $cls->name, ['Exception', 'Error'], true)) {
                continue;
            }
            $decl = $pm->declaringClass !== '' ? $pm->declaringClass : $cls->name;
            $get = $this->fn(ReflectSynth::propAccessor($decl, $pm->name, false));
            $set = $this->fn(ReflectSynth::propAccessor($decl, $pm->name, true));
            $raw = $this->fn(ReflectSynth::propRawSetter($decl, $pm->name));
            $extra = $this->rec('x', [['s', $pm->typeHint], self::d($get), self::d($set), self::d($raw !== '' ? $raw : $set)]);
            $na = 0;
            $at = $this->attrTable($pm->attributes, $decl, 'p', $pm->name, $na);
            $rows[] = $this->row((string)$pn, self::memberFlags($pm->visibility, $pm->isStatic, false, false, $pm->isReadonly)
                | ($pm->hasDefault ? MemoryAbi::RMETA_MEM_HAS_DEFAULT : 0)
                | ($pm->declaringClass === '' || $pm->declaringClass === $cls->name ? MemoryAbi::RMETA_MEM_DECLARED_HERE : 0)
                | ($pm->setVisibility === 'protected' ? MemoryAbi::RMETA_MEM_PROTECTED_SET : 0)
                | ($pm->setVisibility === 'private' ? MemoryAbi::RMETA_MEM_PRIVATE_SET : 0)
                | (isset($cls->virtualProps[$pn]) ? MemoryAbi::RMETA_MEM_VIRTUAL : 0),
                '', 0, 0, $extra, $na, $at, null, null);
        }
        $n = \count($rows);
        return $this->table('q', $rows);
    }

    private function constRows(ClassDef $cls, int &$n): string
    {
        $rows = [];
        foreach ($cls->constAttributes as $cn => $names) {
            $na = 0;
            $at = $this->attrTable($names, $cls->name, 'k', (string)$cn, $na);
            $mods = $cls->constModifiers[$cn] ?? ['public', false];
            $rows[] = $this->row((string)$cn, self::memberFlags($mods[0], false, false, $mods[1], false), '', 0, 0, '', $na, $at, null, null);
        }
        $n = \count($rows);
        return $this->table('k', $rows);
    }

    /** The attribute rows of one member ({@see \Compile\Mir\Passes\EmitLlvmRuntime::attrTableFor}). @param string[] $names */
    private function attrTable(array $names, string $declClass, string $kind, string $member, int &$n): string
    {
        $target = BuiltinAttributes::TARGET_CLASS;
        if ($kind === 'm') { $target = BuiltinAttributes::TARGET_METHOD; }
        elseif ($kind === 'p') { $target = BuiltinAttributes::TARGET_PROPERTY; }
        elseif ($kind === 'a') { $target = BuiltinAttributes::TARGET_PARAMETER; }
        elseif ($kind === 'k') { $target = BuiltinAttributes::TARGET_CLASS_CONSTANT; }
        $counts = [];
        foreach ($names as $an) { $counts[$an] = ($counts[$an] ?? 0) + 1; }
        $rows = [];
        foreach ($names as $k => $an) {
            $args = $this->fn(ReflectSynth::attrFn($declClass, $kind, $member, (int)$k, false));
            if ($args === '') { continue; }
            $new = $this->fn(ReflectSynth::attrFn($declClass, $kind, $member, (int)$k, true));
            $err = $this->m->attrSiteErrors[$declClass . '|' . $kind . '|' . $member . '|' . (string)$k] ?? '';
            $rows[] = [['s', $an], self::d($args), self::d($new), self::i($target), self::i(($counts[$an] ?? 1) > 1 ? 1 : 0), ['s', $err]];
        }
        $n = \count($rows);
        return $this->table('a', $rows);
    }

    private static function arity(MethodMeta $mm): int
    {
        $variadic = 0;
        foreach ($mm->params as $p) {
            if ($p->variadic) { $variadic = 1; }
        }
        return $mm->requiredParams() | (\count($mm->params) << 8) | ($variadic << 16);
    }

    private static function deprecated(MethodMeta $mm): int
    {
        foreach ($mm->attributes as $an) {
            if (\ltrim($an, '\\') === 'Deprecated') { return MemoryAbi::RMETA_MEM_DEPRECATED; }
        }
        return 0;
    }

    private static function memberFlags(string $vis, bool $static, bool $abstract, bool $final, bool $readonly): int
    {
        $f = MemoryAbi::RMETA_MEM_PUBLIC;
        if ($vis === 'protected') { $f = MemoryAbi::RMETA_MEM_PROTECTED; }
        if ($vis === 'private') { $f = MemoryAbi::RMETA_MEM_PRIVATE; }
        if ($static) { $f |= MemoryAbi::RMETA_MEM_STATIC; }
        if ($abstract) { $f |= MemoryAbi::RMETA_MEM_ABSTRACT; }
        if ($final) { $f |= MemoryAbi::RMETA_MEM_FINAL; }
        if ($readonly) { $f |= MemoryAbi::RMETA_MEM_READONLY; }
        return $f;
    }
}
