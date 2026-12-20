<?php

/**
 * The built-in Throwable hierarchy — injected into EVERY program (see Main.php
 * gating / LowerFromAst::$exceptionsSrc) and lowered like any user class, so
 * `throw` / `catch` / `getMessage()` resolve through the normal class machinery.
 *
 * Each Throwable carries the message/code/previous, the thrown location
 * (`line`/`file`) and the captured call stack (`traceNames`/`traceLines`, filled
 * at `new` by EmitLlvm when the program queries a trace).
 *
 * `__mir_bt_frames` turns that captured stack into PHP-shaped frames. It comes
 * from `backtrace.php` for a program that queries a trace, and from the
 * `backtrace_stub.php` one-liner for one that does not — the assoc-frame builder
 * is heavy, and a program that never calls getTrace() should not carry it.
 */

/**
 * php's Throwable DECLARES the accessor set, and code typed against the
 * interface (`function (\Throwable $e) { $e->getMessage(); }` — every
 * set_exception_handler) resolves through it. An empty marker made that an
 * "unknown method" error.
 */
interface Throwable extends Stringable
{
    public function getMessage(): string;
    public function getCode(): int;
    public function getPrevious(): ?Throwable;
    public function getFile(): string;
    public function getLine(): int;
    public function getTrace(): array;
    public function getTraceAsString(): string;
}

class Exception implements Throwable
{
    // Declared in php's order (reflection lists them so); traceNames / traceLines are ours and
    // are left out of the reflection tables (EmitLlvmRuntime::rmetaPropTable).
    protected string $message;
    /** php's __toString cache; unused here, declared so reflection lists it. */
    private string $string = "";
    protected int $code;
    protected string $file = "";
    protected int $line = 0;
    /** @var string[] */ public array $traceNames = [];
    /** @var int[] */ public array $traceLines = [];
    /** @var string[] */ public array $traceFiles = [];
    /** The arguments of the frames this Throwable left (php's trace args keep them alive, #841). @var mixed[] */ public array $traceArgs = [];
    /** php keeps the frames here; ours live in traceNames/traceLines. Declared so reflection (symfony/polyfill-deepclone resets it on a prototype) finds it. */
    private array $trace = [];
    private ?Throwable $previous;

    public function __construct(string $message = "", int $code = 0, ?Throwable $previous = null)
    {
        $this->message = $message;
        $this->code = $code;
        $this->previous = $previous;
    }

    public function getMessage(): string { return $this->message; }
    public function getCode(): int { return $this->code; }
    public function getPrevious(): ?Throwable { return $this->previous; }
    public function getLine(): int { return $this->line; }
    public function getFile(): string { return $this->file; }
    public function getTrace(): array { return __mir_bt_frames($this->traceNames, $this->traceLines, $this->file, $this->traceFiles); }
    public function __toString(): string { return __mc_throwable_string($this); }

    public function getTraceAsString(): string
    {
        $s = "";
        $n = \count($this->traceNames);
        $i = 0;
        while ($i < $n) {
            $f = ($this->traceFiles[$i] ?? '') !== '' ? $this->traceFiles[$i] : $this->file;
            $s = $s . "#" . $i . " " . ($f === "\0" ? "[internal function]" : $f . "(" . $this->traceLines[$i] . ")") . ": " . $this->traceNames[$i] . "()\n";
            $i = $i + 1;
        }
        return $s . "#" . $n . " {main}";
    }
}

class Error implements Throwable
{
    // Declared in php's order (reflection lists them so); traceNames / traceLines are ours and
    // are left out of the reflection tables (EmitLlvmRuntime::rmetaPropTable).
    protected string $message;
    /** php's __toString cache; unused here, declared so reflection lists it. */
    private string $string = "";
    protected int $code;
    protected string $file = "";
    protected int $line = 0;
    /** @var string[] */ public array $traceNames = [];
    /** @var int[] */ public array $traceLines = [];
    /** @var string[] */ public array $traceFiles = [];
    /** The arguments of the frames this Throwable left (php's trace args keep them alive, #841). @var mixed[] */ public array $traceArgs = [];
    /** php keeps the frames here; ours live in traceNames/traceLines. Declared so reflection (symfony/polyfill-deepclone resets it on a prototype) finds it. */
    private array $trace = [];
    private ?Throwable $previous;

    public function __construct(string $message = "", int $code = 0, ?Throwable $previous = null)
    {
        $this->message = $message;
        $this->code = $code;
        $this->previous = $previous;
    }

    public function getMessage(): string { return $this->message; }
    public function getCode(): int { return $this->code; }
    public function getPrevious(): ?Throwable { return $this->previous; }
    public function getLine(): int { return $this->line; }
    public function getFile(): string { return $this->file; }
    public function getTrace(): array { return __mir_bt_frames($this->traceNames, $this->traceLines, $this->file, $this->traceFiles); }
    public function __toString(): string { return __mc_throwable_string($this); }

    public function getTraceAsString(): string
    {
        $s = "";
        $n = \count($this->traceNames);
        $i = 0;
        while ($i < $n) {
            $f = ($this->traceFiles[$i] ?? '') !== '' ? $this->traceFiles[$i] : $this->file;
            $s = $s . "#" . $i . " " . ($f === "\0" ? "[internal function]" : $f . "(" . $this->traceLines[$i] . ")") . ": " . $this->traceNames[$i] . "()\n";
            $i = $i + 1;
        }
        return $s . "#" . $n . " {main}";
    }
}

/**
 * php's Throwable::__toString: the previous chain first, each link joined by
 * `Next`, then this one. An empty message drops the colon, as php does.
 */
function __mc_throwable_string(Throwable $e): string
{
    $prev = $e->getPrevious();
    $head = $prev !== null ? __mc_throwable_string($prev) . "\n\nNext " : "";
    $msg = $e->getMessage();
    return $head . get_class($e) . ($msg !== "" ? ": " . $msg : "") . " in " . $e->getFile() . ":" . $e->getLine()
        . "\nStack trace:\n" . $e->getTraceAsString();
}

/**
 * A finally body threw `$e` while `$old` was pending: `$old` becomes the deepest
 * `previous` of `$e`, unless that would close a cycle (php's
 * zend_exception_set_previous). Called from the IR of a finally's chain pad
 * ({@see \Compile\Mir\Passes\EmitLlvmExceptions::ehChainRegion}).
 */
function __mc_finally_chain(Throwable $e, Throwable $old): void
{
    if ($e === $old) { return; }
    $a = $old->getPrevious();
    while ($a !== null) {
        if ($a === $e) { return; }
        $a = $a->getPrevious();
    }
    $cur = $e;
    $p = $cur->getPrevious();
    while ($p !== null) {
        $cur = $p;
        $p = $cur->getPrevious();
    }
    if ($cur instanceof Exception) {
        $cur->previous = $old;
    } elseif ($cur instanceof Error) {
        $cur->previous = $old;
    }
}

class RuntimeException extends Exception {}
class LogicException extends Exception {}
class InvalidArgumentException extends LogicException {}
class OutOfRangeException extends LogicException {}
class TypeError extends Error {}

/**
 * `==` / `<=>` reached an object that is already being compared — a cyclic
 * graph. php refuses exactly so. Called from the IR of the generic object
 * compare ({@see \Compile\Mir\Passes\EmitLlvmExpr::objCompareRuntime}), never
 * from PHP source.
 */
function __mir_obj_cmp_recursion(): void
{
    throw new Error('Nesting level too deep - recursive dependency?');
}

/**
 * The shape read's throw: a docblock `array{…}` claimed field `$where` holds
 * a `$expected`, the buffer's word says otherwise. Called from the IR the
 * shape check emits ({@see \Compile\Mir\Passes\EmitLlvmArrays}), never from
 * PHP source — it lives here because this file is linked into every module.
 */
function __mir_shape_type_error(mixed $v, string $where, string $expected): void
{
    throw new TypeError($where . ' must be of type ' . $expected . ', ' . get_debug_type($v) . ' given');
}

/**
 * The miss path of an element READ: php warns `Undefined array key …` and reads
 * null; where Zend warns, Manticore throws (#718). One per key channel the IR
 * read used ({@see \Compile\Mir\Passes\EmitLlvmArrays::emitMissThrowingRead}),
 * never called from PHP source. A string key spelling a canonical int is that
 * int key, and php names it unquoted.
 */
function __mir_undefined_key_int(int $k): void
{
    throw new OutOfBoundsException('Undefined array key ' . $k);
}

function __mir_undefined_key_str(string $k): void
{
    if ((string)(int)$k === $k) { __mir_undefined_key_int((int)$k); }
    throw new OutOfBoundsException('Undefined array key "' . $k . '"');
}

function __mir_undefined_key_cell(mixed $k): void
{
    if (\is_string($k)) { __mir_undefined_key_str($k); }
    if ($k === null) { __mir_undefined_key_str(''); }
    __mir_undefined_key_int((int)$k);
}

/** `$s[$i]` past either end: php warns `Uninitialized string offset N` and reads "". */
function __mir_uninit_str_offset(int $i): void
{
    throw new OutOfBoundsException('Uninitialized string offset ' . $i);
}

/**
 * A typed property bound by reference to a param of another scalar type —
 * php refuses the binding. `$head` / `$tail` frame the value's type, the one
 * runtime part. Called from the IR ({@see \Compile\Mir\Passes\EmitLlvmLocals::
 * byRefAddrOf}), never from PHP source.
 */
function __mir_byref_type_error(mixed $v, string $head, string $tail): void
{
    throw new TypeError($head . get_debug_type($v) . $tail);
}

/**
 * A string offset that arrived as a CELL or a STRING → the byte offset php
 * uses. Called from the IR ({@see \Compile\Mir\Passes\EmitLlvmArrays::
 * coerceStrOffset}), never from PHP source. An integer string (surrounding
 * whitespace allowed) is that int; a float form, an overflow or no leading
 * integer at all is php's TypeError, and so is an array or an object. An
 * integer followed by other bytes (`"1x"`) is where php WARNS `Illegal string
 * offset` and reads the leading int — here it throws that text (where Zend
 * warns, Manticore throws). null / bool / float are the same case: php warns
 * `String offset cast occurred` and uses the cast, so they throw that text.
 * Only a READ or a WRITE comes here; isset / empty / `??` take the keys below.
 */
function __mir_str_offset(mixed $k): int
{
    if (\is_int($k)) { return $k; }
    if (\is_array($k) || \is_object($k)) {
        throw new TypeError('Cannot access offset of type ' . (\is_object($k) ? \get_class($k) : 'array') . ' on string');
    }
    if (!\is_string($k)) { throw new TypeError('String offset cast occurred'); }
    $form = __mir_str_offset_form($k);
    if ($form === 2) {
        throw new TypeError('Cannot access offset of type string on string');
    }
    if ($form === 1) {
        throw new TypeError('Illegal string offset "' . $k . '"');
    }
    return (int)$k;
}

/**
 * `isset($s[$k])`'s key: the offset, or PHP_INT_MIN — out of range for every
 * string — when php's isset answers false whatever the length: any string
 * that is not a plain integer string, any array or object. `empty` and `??`
 * probe through it too.
 */
function __mir_str_offset_isset_key(mixed $k): int
{
    if (\is_array($k) || \is_object($k)) { return \PHP_INT_MIN; }
    if (!\is_string($k)) { return (int)$k; }
    if (__mir_str_offset_form($k) !== 0) { return \PHP_INT_MIN; }
    return (int)$k;
}

/**
 * `$s[$k] ?? d`'s presence key — and the key of every INNER fetch of an
 * isset / empty / `??` chain (`$s['1x'][0]`), which php makes in the same
 * mode: read like the offset itself ("1x", an array or object throws), except
 * that a non-numeric string is simply absent (PHP_INT_MIN, no string has it)
 * and null / bool / float cast without a warning.
 */
function __mir_str_offset_coalesce_key(mixed $k): int
{
    if (\is_string($k) && __mir_str_offset_form($k) === 2) { return \PHP_INT_MIN; }
    if (!\is_string($k) && !\is_array($k) && !\is_object($k)) { return (int)$k; }
    return __mir_str_offset($k);
}

/**
 * php's `is_numeric_string_ex` verdict on a string offset: 0 = an integer
 * string, 1 = an integer followed by other bytes, 2 = anything else (a float
 * form such as `1.`, `.5`, `1e5`, an int overflow, no leading integer).
 */
function __mir_str_offset_form(string $k): int
{
    $n = \strlen($k);
    $i = 0;
    while ($i < $n && __mir_str_offset_ws($k[$i])) { $i++; }
    $neg = false;
    if ($i < $n && ($k[$i] === '+' || $k[$i] === '-')) { $neg = $k[$i] === '-'; $i++; }
    while ($i < $n && $k[$i] === '0') { $i++; }
    $start = $i;
    while ($i < $n && __mir_str_offset_digit($k[$i])) { $i++; }
    $digits = $i - $start;
    $hadZero = $start > 0 && $k[$start - 1] === '0';
    if ($digits === 0 && !$hadZero) { return 2; }
    if ($digits > 19) { return 2; }
    if ($digits === 19) {
        $cmp = \strcmp(\substr($k, $start, 19), '9223372036854775808');
        if ($cmp > 0 || ($cmp === 0 && !$neg)) { return 2; }
    }
    if ($i < $n && $k[$i] === '.') { return 2; }
    if ($i < $n && ($k[$i] === 'e' || $k[$i] === 'E')) {
        $j = $i + 1;
        if ($j < $n && ($k[$j] === '+' || $k[$j] === '-')) { $j++; }
        if ($j < $n && __mir_str_offset_digit($k[$j])) { return 2; }
    }
    while ($i < $n && __mir_str_offset_ws($k[$i])) { $i++; }
    return $i === $n ? 0 : 1;
}

function __mir_str_offset_ws(string $c): bool
{
    $o = \ord($c);
    return $o === 32 || ($o >= 9 && $o <= 13);
}

function __mir_str_offset_digit(string $c): bool
{
    $o = \ord($c);
    return $o >= 48 && $o <= 57;
}

class ArgumentCountError extends TypeError {}
class ValueError extends Error {}
class ArithmeticError extends Error {}
class DivisionByZeroError extends ArithmeticError {}
class AssertionError extends Error {}
class CompileError extends Error {}
class ParseError extends CompileError {}
class UnhandledMatchError extends Error {}
class ClosedGeneratorException extends Exception {}

/**
 * Exception carrying an error severity — what an error handler rethrows
 * (`throw new ErrorException($msg, 0, $errno, $file, $line)`). An explicit
 * `$filename` / `$line` replaces the position the `new` recorded.
 */
class ErrorException extends Exception
{
    protected int $severity = 1;
    // The `new` site is recorded AFTER the constructor returns, so an explicit
    // position is kept here and served by the accessors.
    private ?string $__efile = null;
    private ?int $__eline = null;

    public function __construct(
        string $message = "",
        int $code = 0,
        int $severity = 1,
        ?string $filename = null,
        ?int $line = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
        $this->severity = $severity;
        $this->__efile = $filename;
        $this->__eline = $line;
    }

    public function getFile(): string
    {
        return $this->__efile ?? $this->file;
    }

    public function getLine(): int
    {
        return $this->__eline ?? $this->line;
    }

    final public function getSeverity(): int
    {
        return $this->severity;
    }
}

/** The message of an UnhandledMatchError, as php renders the subject. */
function __mc_unhandled_match_msg(mixed $v): string
{
    if (\is_string($v)) {
        $t = \strlen($v) > 15 ? \substr($v, 0, 15) . '...' : $v;
        return "Unhandled match case '" . \addcslashes($t, "\\") . "'";
    }
    if (\is_int($v)) { return 'Unhandled match case ' . $v; }
    if (\is_float($v)) { return 'Unhandled match case ' . \var_export($v, true); }
    if (\is_bool($v)) { return 'Unhandled match case ' . ($v ? 'true' : 'false'); }
    if ($v === null) { return 'Unhandled match case NULL'; }
    if (\is_object($v)) {
        $en = __mir_enum_name($v);
        if ($en !== '') { return 'Unhandled match case ' . $en; }
    }
    return 'Unhandled match case of type ' . \get_debug_type($v);
}

// The rest of SPL's exception tree, with php's exact parentage — `catch
// (LogicException)` has to catch a BadMethodCallException, and `catch
// (RuntimeException)` an OutOfBoundsException, or a handler silently stops
// handling. Every symfony and doctrine package throws from this set:
// BadMethodCallException from an unimplemented interface method,
// OutOfBoundsException from a container miss, UnexpectedValueException from a
// failed assertion about a value's shape.
//
// Declared here rather than in src/Runtime/Stdlib because the stdlib `.sig`
// carries FUNCTIONS ONLY — a class declared there is never registered by a user
// program, so `instanceof` and `catch` would read false in user code while the
// stdlib's own throw sites saw it. Same reason Resource lives in the prelude.
class BadFunctionCallException extends LogicException {}
class BadMethodCallException extends BadFunctionCallException {}
class DomainException extends LogicException {}
class LengthException extends LogicException {}
class OutOfBoundsException extends RuntimeException {}
class OverflowException extends RuntimeException {}
class RangeException extends RuntimeException {}
class UnderflowException extends RuntimeException {}
class UnexpectedValueException extends RuntimeException {}

// json_encode/json_decode with JSON_THROW_ON_ERROR. Extends Exception, not
// RuntimeException — php's own hierarchy, and code that catches
// RuntimeException around a json call must NOT swallow it.
class JsonException extends Exception {}

// request_parse_body() on a body it cannot parse: no content type, or one php does not parse (JSON).
final class RequestParseBodyException extends Exception {}

/**
 * `assert($cond, $description)` — php CLI ships zend.assertions=1, so the
 * assertion is EVALUATED and a falsy result throws AssertionError. (The
 * `zend.assertions=-1` production mode, where the call compiles away entirely,
 * has no equivalent here: there is no php.ini.) A string description becomes
 * the message; a Throwable description is thrown as-is, exactly as php does.
 */
function assert(mixed $assertion, mixed $description = null): bool
{
    if ($assertion) { return true; }
    if ($description instanceof Throwable) { throw $description; }
    if (is_string($description) && $description !== '') { throw new AssertionError($description); }
    throw new AssertionError('assert(false)');
}

/**
 * A float into an int sink (a parameter, a property, a return; {@see \Compile\Mir\Passes\TypeCheck::intSink}): NaN,
 * an infinity or a value out of the int range raise `$err` (php's text for that sink); a fractional value php only
 * deprecates ("Implicit conversion from float 2.5 to int loses precision") raises that text (a deprecation throws).
 */
function __mir_float_int_sink(float $f, string $err): int
{
    if (!($f >= -9.2233720368547758E+18 && $f < 9.2233720368547758E+18)) {
        throw new TypeError($err);
    }
    if (\floor($f) != $f) {
        throw new TypeError('Implicit conversion from float ' . $f . ' to int loses precision');
    }
    return (int)$f;
}

/**
 * A string into an int sink: a non-numeric string, or a float-string out of the int range, raises `$err`; a
 * fractional float-string raises php's deprecation text ("Implicit conversion from float-string "2.5" to int …").
 */
function __mir_string_int_sink(string $s, string $err): int
{
    if (!\is_numeric($s)) {
        throw new TypeError($err);
    }
    if (\is_int($s + 0)) {
        return (int)$s;
    }
    $f = (float)$s;
    if (!($f >= -9.2233720368547758E+18 && $f < 9.2233720368547758E+18)) {
        throw new TypeError($err);
    }
    if (\floor($f) != $f) {
        throw new TypeError('Implicit conversion from float-string "' . $s . '" to int loses precision');
    }
    return (int)$f;
}
