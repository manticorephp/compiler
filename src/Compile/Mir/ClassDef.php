<?php

namespace Compile\Mir;

/**
 * Class layout descriptor carried on the {@see Module}.
 *
 * Object ABI:
 *   offset 0  : ptr class descriptor ({i64 class_id, ptr drop_fn})
 *   offset 8  : i64 refcount
 *   offset 16 : property 0
 *   offset 24 : property 1
 *   …          (8 bytes each, declaration order)
 *
 * `propertyNames` is the ordered list used to compute offsets;
 * `propertyTypes` maps each name to its MIR {@see Type} so
 * `InferTypes` can resolve `$obj->prop` reads and `EmitLlvm` can
 * pick the right load/store coercion. Methods live in the module's
 * function list under the `Class__method` mangled name — this
 * descriptor only tracks which method names exist for dispatch
 * resolution.
 */
final class ClassDef
{
    /**
     * Stable, cross-object class identity: same FQN → same id in EVERY compiled
     * object. A per-module sequential class_id collides across the user.o /
     * stdlib.o boundary (id N = a different class in each object), which
     * corrupts cross-object drop / method-dispatch / instanceof — the rc=139
     * two-object fault. A content hash of the FQN is identical everywhere, so
     * the boundary is safe (worst case for a class only one object knows = a
     * missing drop case = a leak, never a wrong-layout free) — and a generic
     * runtime helper may recognise a class by it.
     *
     * Bounded polynomial hash: `h*131` stays far under PHP_INT_MAX, so the
     * value is IDENTICAL under Zend (which promotes int overflow to float) and
     * the native self-host runtime (which wraps i64) — otherwise the seed and
     * the self-built compiler would assign different ids and the byte-identical
     * fixpoint would break. Positive + non-zero (0 is the "no class" sentinel).
     */
    public static function stableId(string $fqn): int
    {
        $h = 0;
        $n = \strlen($fqn);
        for ($i = 0; $i < $n; $i = $i + 1) {
            $h = ($h * 131 + \ord(\substr($fqn, $i, 1))) % \Compile\MemoryAbi::CLASS_ID_LIMIT;
        }
        if ($h === 0) { $h = 1; }
        return $h;
    }

    /**
     * @param string[]            $propertyNames ordered, for offsets
     * @param array<string, Type> $propertyTypes name → type
     * @param array<string, true> $methodNames   declared method names
     * @param string[]            $interfaces
     * @param string[]            $staticPropNames
     * @param array<string, array{get: ?string, set: ?string}> $propHooks
     * @param Type[]              $staticPropTypes
     */
    public function __construct(
        public readonly string $name,
        public readonly int $classId,
        public array $propertyNames,
        public array $propertyTypes,
        public array $methodNames,
        public string $parent = '',
        public array $interfaces = [],
        public array $staticPropNames = [],
        public array $staticPropTypes = [],
        public bool $isStruct = false,
        public bool $hasBag = false,
        /**
         * PHP 8.4 property hooks: property name → ['get' => symbol|null,
         * 'set' => symbol|null], where symbol is the pre-mangle hook-method name
         * (`<DeclaringClass>____hook_<prop>_get`). Inherited from the parent.
         * @var array<string, array{get: ?string, set: ?string}>
         */
        public array $propHooks = [],
    ) {}

    /** Declared shape of each method — visibility, static, params, return hint.
     *  `$methodNames` answers only "does it exist"; this is what tells a static
     *  method from an instance one, and is the source the reflection metadata
     *  tables are emitted from.
     *
     *  NOT keyed identically to `$methodNames`, in BOTH directions:
     *   - it carries INHERITED methods, which `$methodNames` does not (that one
     *     is declared + trait-mixed only);
     *   - a compiler-synthesised entry (a `__hook_<prop>_get`, or the ctor
     *     synthesised for defaulted props) appears in `$methodNames` with NO
     *     entry here, because no user declaration exists to describe.
     *  So a consumer must treat a missing key as "not user-declared", never as
     *  an error, and must not assume the two agree on size.
     *
     *  Insertion order is own → trait → inherited, matching what PHP's
     *  `ReflectionClass::getMethods()` reports (verified against php 8.5).
     *  @var array<string, MethodMeta> */
    public array $methodMeta = [];

    /** Class-level `#[Attr]` names, verbatim as written (no namespace
     *  resolution — the compiler's own attribute lookups are raw string
     *  matches, and this inherits that).
     *  @var string[] */
    public array $attributes = [];

    /** Own class-constant `#[Attr]` names by constant name (same form as {@see $attributes}).
     *  @var array<string, string[]> */
    public array $constAttributes = [];

    /** @var array<string, array{string, bool}> constant => [visibility, final], beside {@see $constAttributes} */
    public array $constModifiers = [];

    /** `final class` / `abstract class` — PHP reports these, and nothing in MIR
     *  recorded them because dispatch never needed to ask. */
    public bool $isFinal = false;

    /** Declared `readonly class`: an undeclared-property write is `Error: Cannot create
     *  dynamic property`. Carried across the `.sig` as `roclass`. */
    public bool $isReadonlyClass = false;
    public bool $isAbstract = false;

    /** Names of properties declared `array` (or a typed array). `clone` must
     *  value-copy their array slot even when a bare `array` hint erased the
     *  element type to unknown (else the clone aliases the original's buffer).
     *  @var array<string, bool> */
    public array $propertyArrayHinted = [];

    /** Names of properties whose array type came from an ELEMENT-ONLY doc form
     *  (`T[]` / `array<V>`), which commits the element and says nothing about
     *  the keys. The property analogue of {@see Param::$docList}: a whole-array
     *  store of a string-keyed array moves the slot to the tagged key channel
     *  instead of leaving it reading a string key as a packed index.
     *  @var array<string, bool> */
    public array $propertyDocList = [];

    /** Names of bare-`array` properties whose element type was GUESSED from a
     *  homogeneous list-literal default (`public array $a = ['a']`) — no claim:
     *  a store of another kind widens the slot to cells instead of being ignored.
     *  @var array<string, bool> */
    public array $propertyElemGuessed = [];

    /** Names of `readonly` properties — a write from outside the declaring class
     *  scope is a fatal `Error` (Cannot modify readonly property).
     *  @var array<string, bool> */
    public array $propertyReadonly = [];

    /** Declared `@template` parameters, in order (`['T']` for `@template T`). A
     *  use site binds them positionally via {@see Type::$typeArgs}.
     *  @var string[] */
    public array $typeParams = [];

    /** Method name → its declared return type STILL CARRYING type variables
     *  (`T`, `T[]`). The MIR signature holds the erased form, because the class
     *  has one shared compiled body; this un-erased copy exists only so a call
     *  site with a bound receiver (`Box<Tag>`) can substitute and type the
     *  result concretely.
     *  @var array<string, Type> */
    public array $genericReturns = [];

    /** `@template T of Animal` — the upper bound of a type parameter. Not a check:
     *  a bounded `T` erases to the BOUND (a raw pointer) instead of a tagged cell.
     *  @var array<string, Type> */
    public array $typeParamBounds = [];

    /** `@template T = int` — the type a parameter takes when a use site names none.
     *  @var array<string, Type> */
    public array $typeParamDefaults = [];

    /** The generic class this one is a REIFIED specialization of (`Box` for
     *  `Box$of$float`), or '' for an ordinary class. The specialization also
     *  carries the origin as its {@see $parent}, which is what makes
     *  `instanceof Box`, `catch (Box)` and virtual dispatch on a bare `Box`
     *  receiver keep seeing it — they all walk the parent chain. */
    public string $originClass = '';

    /** `#[TypeDef(repr: …)]` — the machine type this value type declares
     *  (`u8`, `i32`, `f32`). Empty for an ordinary class. A TypeDef ClassDef is
     *  NEVER added to the module's class list: it exists only so the front end
     *  can resolve `$c->value` / `$byte->method()` against a declaration that has no runtime
     *  form at all. See {@see Passes\LowerTypeDefs}. */
    public string $typeDefRepr = '';

    /** The single property a `#[TypeDef]` carries — the value itself. */
    public string $typeDefProp = '';

    /** The name PHP must report — `Box` for every `Box$of$T`. `get_class()`,
     *  `::class` and var_dump print THIS, never the internal spec name. Empty
     *  for an ordinary class, which is its own display name. */
    public string $displayName = '';

    /** Names of properties whose DECLARED type can never hold an object —
     *  `array`, `?array`, `array<K,V>|null`, a scalar. Its slot may still be a
     *  cell; php's type check is what keeps an object (and so a `foreach` that
     *  runs user code) out. @var array<string, bool> */
    public array $propertyNeverObject = [];

    /** The name this class reports to PHP (`get_class`, `::class`, var_dump). */
    public function display(): string
    {
        return $this->displayName !== '' ? $this->displayName : $this->name;
    }

    /** The arguments this class passes to its generic PARENT, from
     *  `/** @extends Base<T> *\/`. May itself mention this class's own type
     *  parameters — climbing the chain re-maps them.
     *  @var Type[] */
    public array $parentTypeArgs = [];

    /** Whether this class carries a dynamic-property bag. */
    public function usesBag(): bool
    {
        return $this->hasBag;
    }

    /**
     * Byte offset of the dynamic-property bag (an assoc ptr) placed
     * after the declared properties; -1 when the class has no bag.
     */
    public function bagOffset(): int
    {
        if (!$this->hasBag) { return -1; }
        if ($this->bagOffsetFixed >= 0) { return $this->bagOffsetFixed; }
        return $this->layoutEnd();
    }

    /**
     * A bag offset AGREED across a class hierarchy, or -1 for "after my own
     * properties".
     *
     * The default is wrong the moment a base and a subclass both carry a bag:
     * the base's `layoutEnd()` is the middle of the subclass's layout, so a
     * base-typed pointer writing the bag lands in a property the child
     * declares. One offset — the deepest `layoutEnd()` in the hierarchy — makes
     * every instance agree, at the cost of a hole in the shallower ones.
     * {@see Passes\EmitLlvm::grantBagsForDynamicStores} sets it.
     */
    public int $bagOffsetFixed = -1;

    /**
     * Byte offset just past the last property — where the bag goes, and what the
     * instance size is built from.
     *
     * Each slot is aligned to its own width, so a narrow property can never leave
     * the NEXT one straddling a word. With every slot 8 bytes wide (today) the
     * alignment is a no-op and this is exactly `header + 8 * count`.
     */
    private function layoutEnd(): int
    {
        $off = $this->headerSize();
        foreach ($this->propertyNames as $name) {
            $w = $this->propertyWidth($name);
            $off = $this->alignUp($off, $w) + $w;
        }
        return $this->alignUp($off, 8) + ($this->mapAt >= 0 ? 8 * ($this->initMapWords + $this->boundMapWords) : 0);
    }

    private function alignUp(int $off, int $align): int
    {
        $rem = $off % $align;
        return $rem === 0 ? $off : $off + ($align - $rem);
    }

    /** Whether this class directly declares static property `$name`. */
    public function hasStaticProp(string $name): bool
    {
        foreach ($this->staticPropNames as $n) {
            if ($n === $name) { return true; }
        }
        return false;
    }

    /** Header bytes before the first property (0 for `#[Struct]`). */
    public function headerSize(): int
    {
        return $this->isStruct ? 0 : \Compile\MemoryAbi::OBJECT_HEADER_SIZE;
    }

    /** Slots narrower than a word: property name → 1 / 2 / 4, from the `repr` of
     *  the `#[TypeDef]` it is declared as. Filled at lowering, where the TypeDef
     *  table is in scope. Absent → a full 8-byte word.
     *  @var array<string, int> */
    public array $propertyWidths = [];

    /** Narrow slots that must SIGN-extend on load (`i8`/`i16`/`i32`, not `u*`).
     *  @var array<string, bool> */
    public array $propertySigned = [];

    /** Narrow slots holding an `f32` — a float, not an integer.
     *  @var array<string, bool> */
    public array $propertyFloat32 = [];

    /** True when declared inside the injected prelude (the `[0, $preludeCount)`
     *  statement window). Reflection Ф2 uses it to decide a synthesized invoke
     *  trampoline's linkage. DELIBERATELY LAST: adding a field mid-struct shifts
     *  the offsets of `originClass` / `interfaces` etc., which re-triggers the
     *  latent `ClassDef|null`-typed-non-null SIGSEGV in {@see
     *  Passes\EmitLlvm::classIsA} (a layout-shift landmine that comment documents).
     *  Keeping it at the end leaves every existing field's offset untouched. */
    public bool $isPreludeClass = false;

    /** Declared shape of each instance property — visibility, static, readonly,
     *  the as-written type hint. `propertyNames`/`propertyTypes` answer layout;
     *  this is the reflection source `ReflectionProperty` reads. Own → inherited,
     *  matching php's getProperties() order. A missing key = not user-declared
     *  (e.g. a compiler-synthesised slot), never an error. Appended LAST for the
     *  same offset-stability reason as {@see $isPreludeClass}.
     *  @var array<string, PropertyMeta> */
    public array $propertyMeta = [];

    /** True when this class was IMPORTED from a library `.sig` rather than
     *  declared here: its methods, its class descriptor, its reflection
     *  metadata and its static-property cells are all defined in that library's
     *  `.o`, so this module must declare them and emit none of them. Appended
     *  LAST for the same offset-stability reason as {@see $isPreludeClass}. */
    public bool $isExternClass = false;

    /**
     * Width in bytes of `$prop`'s slot: 8 unless the property is declared as a
     * `#[TypeDef]` whose `repr` is narrower.
     *
     * This is the ONE place a slot's size is decided — the emitter never assumes
     * eight — which is what makes `repr` an honest promise rather than a validated
     * label. See {@see Passes\LowerTypeDefs}.
     */
    public function propertyWidth(string $prop): int
    {
        return $this->propertyWidths[$prop] ?? 8;
    }

    /**
     * Slot name of `$decl`'s private `$prop` in a subclass that declares the same
     * name: php's `\0Decl\0prop`. Everything is keyed by property name, so the two
     * properties need two names. Spelled as an identifier because generated dump
     * and serialize code reads a slot as `$v->slot`; no leading `__`, which the init
     * map reserves for compiler slots.
     */
    public static function shadowSlot(string $decl, string $prop): string
    {
        return '_shadow__' . \str_replace('\\', '__', \ltrim($decl, '\\')) . '__' . $prop;
    }

    /** The name php shows for a slot. */
    public function propDisplayName(string $slot): string
    {
        return isset($this->propertyMeta[$slot]) ? $this->propertyMeta[$slot]->name : $slot;
    }

    public function isShadowSlot(string $slot): bool
    {
        return $this->propDisplayName($slot) !== $slot;
    }

    /** @var array<string, int> */
    private array $offsetMap = [];
    private int $offsetMapNames = -1;
    private int $offsetMapWidths = -1;

    /** Byte offset of `$prop` within an instance, or -1 if unknown. */
    public function propertyOffset(string $prop): int
    {
        // Memoized per layout; a different property/width count (lowering and sig
        // import still fill them) drops it.
        $nn = \count($this->propertyNames);
        $nw = \count($this->propertyWidths);
        if ($nn !== $this->offsetMapNames || $nw !== $this->offsetMapWidths) {
            $map = [];
            $off = $this->headerSize();
            foreach ($this->propertyNames as $i => $name) {
                if ($i === $this->mapAt) { $off = $off + 8 * ($this->initMapWords + $this->boundMapWords); }
                $w = $this->propertyWidth($name);
                $off = $this->alignUp($off, $w);
                if (!isset($map[$name])) { $map[$name] = $off; }
                $off = $off + $w;
            }
            $this->offsetMap = $map;
            $this->offsetMapNames = $nn;
            $this->offsetMapWidths = $nw;
        }
        return $this->offsetMap[$prop] ?? -1;
    }

    /** Instance size in bytes: header + every property's slot + the bag slot
     *  + the init bitmap. */
    public function instanceSize(): int
    {
        $end = $this->layoutEnd();
        if ($this->hasBag) {
            $bag = $this->bagOffset();
            $end = ($bag > $end ? $bag : $end) + 8;
        }
        if ($this->initMapOffset >= 0) {
            $mapEnd = $this->initMapOffset + 8 * ($this->initMapWords + $this->boundMapWords);
            if ($mapEnd > $end) { $end = $mapEnd; }
        }
        return $end;
    }

    /** Zend's `internal` class: declared by the prelude or the runtime library
     *  (php's own classes), not by the program or a user library.
     *  {@see \Compile\MemoryAbi::RMETA_FLAG_INTERNAL}. */
    public bool $isInternal = false;

    /** Typed instance properties that may still be uninitialized at a read.
     *  Includes inherited slots and typed promoted slots when allocation can
     *  bypass the constructor. A read of one that was never written throws.
     *  @var array<string, bool> */
    public array $propertyMaybeUninit = [];

    /** Hooked properties with no backing store (name => true); php omits them
     *  from var_dump, print_r, var_export, serialize and `(array)`.
     *  @var array<string, bool> */
    public array $virtualProps = [];

    /** Byte offset of the per-object init bitmap, or -1 (no bitmap). AGREED
     *  across the whole class tree, like {@see $bagOffsetFixed}; set by
     *  {@see Passes\EmitLlvm::grantInitMaps}. {@see \Compile\MemoryAbi::INIT_MAP_SLOT_BYTES} */
    public int $initMapOffset = -1;

    /** 64-bit words in the bitmap. */
    public int $initMapWords = 0;

    /** 64-bit words of bound bits past the init words: a set one says the slot holds a reference box (native). */
    public int $boundMapWords = 0;

    /** Properties whose stores set their bit: every maybe-uninit property of
     *  ANY class in the tree, so an instance read through a base type finds its
     *  bit set whichever class in the tree wrote it. @var array<string, bool> */
    public array $initMapProps = [];

    /** Bit of `$prop` in the init bitmap, or -1 when its stores set none. One
     *  bit per word-wide slot past the header: a function of the OFFSET, so it
     *  is the same in every class that puts `$prop` at the same place. */
    public function initMapBit(string $prop): int
    {
        if ($this->initMapOffset < 0 || !isset($this->initMapProps[$prop])) { return -1; }
        $off = $this->propertyOffset($prop);
        if ($off < 0 || $this->propertyWidth($prop) !== 8) { return -1; }
        // the bound words a placed map carries are no slots: bits number the same with and without them
        if ($this->mapAt >= 0 && $off > $this->initMapOffset) { $off = $off - 8 * $this->boundMapWords; }
        return \intdiv($off - $this->headerSize(), \Compile\MemoryAbi::INIT_MAP_SLOT_BYTES);
    }

    /** The init bitmap sits inside the layout, before this property (its number in {@see $propertyNames}); -1: past it. */
    private int $mapAt = -1;

    /**
     * Put an init bitmap of `$words` words before property number `$at`: where a class compiled into a library keeps it, a
     * place no subclass of the program linking the library moves ({@see \Compile\Native\ClassTable::grantInitMaps}).
     */
    public function placeInitMap(int $at, int $words, int $bound = 0): void
    {
        $this->mapAt = $at;
        $this->initMapWords = $words;
        $this->boundMapWords = $bound;
        $this->offsetMapNames = -1;
        $this->initMapOffset = $this->headerSize() + 8 * $at;
    }

    /** Byte offset of the word holding bound bit `$bit` (the init bit's number). */
    public function boundMapAt(int $bit): int
    {
        return $this->initMapOffset + 8 * ($this->initMapWords + \intdiv($bit, \Compile\MemoryAbi::INIT_MAP_WORD_BITS));
    }

    /** Whether a read of `$prop` through this class must test its bit. */
    public function initChecked(string $prop): bool
    {
        return isset($this->propertyMaybeUninit[$prop]) && $this->initMapBit($prop) >= 0;
    }
}
