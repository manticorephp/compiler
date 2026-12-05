<?php
// @allow-undefined-traps
// a method a required parameter of which is hinted with a class nothing declares (FFICaster's CType without ext/ffi) never runs
final class Stub { public function __construct(public string $v) {} }
final class Caster {
    /** @var array<string, array{0: string, 1: string}> */
    public static array $casters = ['Absent\FFI\CData' => [self::class, 'castPointer'], 'Stub' => [self::class, 'castStub']];
    public static function castStub(Stub $s, int $kind): array { return ['~v' => $s->v, '~k' => $kind]; }
    private static function fn(int $k): array { return ['~ret' => new Stub('r' . $k), '~args' => [1, 2]]; }
    private static function str(string $s): string|Stub { return strlen($s) > 3 ? new Stub($s) : $s; }
    public static function castPointer(\Absent\FFI\CType $type, int $kind, ?array $data = null): array
    {
        if (null === $data) { return ['~0' => $type]; }
        return match ($kind) {
            1 => ['~cdata' => self::str($data[0])],
            2 => self::fn($kind),
            default => ['~cdata' => $data[0]],
        };
    }
    public static function cast(object $o, int $kind): array
    {
        $cb = self::$casters[get_class($o)] ?? null;
        return $cb === null ? [] : $cb($o, $kind);
    }
}
echo json_encode(Caster::cast(new Stub('a'), 2)), json_encode(Caster::cast(new stdClass(), 1)), "\n";
