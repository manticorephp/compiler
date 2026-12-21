<?php

/**
 * The DateTime class family.
 *
 * These live in the PRELUDE, not in src/Runtime, because the stdlib `.sig`
 * carries FUNCTIONS ONLY: a class declared in the stdlib is invisible to a user
 * program (`instanceof` reads false and properties come back as raw bits — the
 * bug documented on \Resource).
 *
 * All the real work is in the stdlib, reached through a SCALAR-ONLY boundary:
 * every __mc_* call below takes and returns ints and strings. Nothing here
 * hands an array or an object across, which is what keeps the whole family
 * clear of the cell/erasure family — and, because no stdlib signature names a
 * DateTime* class, lets this file stay demand-gated instead of unconditional.
 *
 * Two deliberate shapes:
 *   - A moment is (int $ts UTC seconds, int $us) plus THREE zone scalars. There
 *     is no object-typed property anywhere: a DateTimeZone is rebuilt on demand
 *     rather than stored, which is what dodges the `\Resource|false`-style
 *     field erasure.
 *   - DateTime and DateTimeImmutable DUPLICATE their method bodies instead of
 *     sharing a base with a `static` return type. Late static binding is
 *     exactly the shape that erases to a cell here; every method below has a
 *     concrete return type.
 */

interface DateTimeInterface
{
    // The named format constants live on the interface in PHP 8; DateTime /
    // DateTimeImmutable inherit them (so both `DateTimeInterface::RFC3339` and
    // `DateTime::RFC3339` resolve through the implements walk).
    public const ATOM = 'Y-m-d\TH:i:sP';
    public const COOKIE = 'l, d-M-Y H:i:s T';
    public const ISO8601 = 'Y-m-d\TH:i:sO';
    public const ISO8601_EXPANDED = 'X-m-d\TH:i:sP';
    public const RFC822 = 'D, d M y H:i:s O';
    public const RFC850 = 'l, d-M-y H:i:s T';
    public const RFC1036 = 'D, d M y H:i:s O';
    public const RFC1123 = 'D, d M Y H:i:s O';
    public const RFC7231 = 'D, d M Y H:i:s \G\M\T';
    public const RFC2822 = 'D, d M Y H:i:s O';
    public const RFC3339 = 'Y-m-d\TH:i:sP';
    public const RFC3339_EXTENDED = 'Y-m-d\TH:i:s.vP';
    public const RSS = 'D, d M Y H:i:s O';
    public const W3C = 'Y-m-d\TH:i:sP';

    public function format(string $format): string;
    public function getTimestamp(): int;
    public function getOffset(): int;
    public function getTimezone(): DateTimeZone;
    public function diff(DateTimeInterface $targetObject, bool $absolute = false): DateInterval;
    public function __mcTs(): int;
    public function __mcUs(): int;
    public function __mcZoneName(): string;
    public function __mcZoneType(): int;
    public function __mcZoneOffset(): int;
}

/** The zone of a `{date, timezone_type, timezone}` state; php's Error when the state is not one. */
function __mc_dt_state_zone(array $data, string $cls): DateTimeZone
{
    if (!isset($data['date'], $data['timezone_type'], $data['timezone'])
        || !\is_string($data['date']) || !\is_int($data['timezone_type']) || !\is_string($data['timezone'])) {
        throw new Error('Invalid serialization data for ' . $cls . ' object');
    }
    return new DateTimeZone($data['timezone']);
}

function __mc_dt_state_ts(string $date, DateTimeZone $tz): int
{
    $p = \strpos($date, '.');
    $t = \__mc_strtotime_core($p === false ? $date : \substr($date, 0, $p), \time(), $tz->__mcId(), 0);
    // A fixed offset is no zone of the tz database: the core read the wall clock as UTC.
    return $tz->__mcType() === 1 ? $t - $tz->__mcOffset() : $t;
}

function __mc_dt_state_us(string $date): int
{
    $p = \strpos($date, '.');
    return $p === false ? 0 : (int)\str_pad(\substr($date, $p + 1, 6), 6, '0');
}

class DateError extends Error {}
class DateObjectError extends DateError {}
class DateRangeError extends DateError {}
class DateException extends Exception {}
class DateInvalidTimeZoneException extends DateException {}
class DateInvalidOperationException extends DateException {}
class DateMalformedStringException extends DateException {}
class DateMalformedIntervalStringException extends DateException {}
class DateMalformedPeriodStringException extends DateException {}

/**
 * A timezone. Carries only its NAME and an integer handle into the stdlib zone
 * registry — never a parsed transition table.
 *
 * $type mirrors PHP's: 1 a fixed offset, 2 an abbreviation, 3 a tz-database
 * identifier.
 */
class DateTimeZone
{
    public const AFRICA = 1;
    public const AMERICA = 2;
    public const ANTARCTICA = 4;
    public const ARCTIC = 8;
    public const ASIA = 16;
    public const ATLANTIC = 32;
    public const AUSTRALIA = 64;
    public const EUROPE = 128;
    public const INDIAN = 256;
    public const PACIFIC = 512;
    public const UTC = 1024;
    public const ALL = 2047;
    public const ALL_WITH_BC = 4095;
    public const PER_COUNTRY = 4096;

    private string $tzname = '';
    private int $tztype = 3;
    private int $tzoffset = 0;
    private int $tzid = -1;

    public function __construct(string $timezone = 'UTC')
    {
        $m = [];
        if (\preg_match('/^([+-])(\d{2}):?(\d{2})$/', $timezone, $m) === 1) {
            $off = (int)$m[2] * 3600 + (int)$m[3] * 60;
            $this->tzoffset = $m[1] === '-' ? -$off : $off;
            $this->tztype = 1;
            $this->tzname = $timezone;
            $this->tzid = \__mc_tz_open('UTC');
            return;
        }
        $zid = \__mc_tz_open($timezone);
        if ($zid < 0) {
            $ao = \__mc_dt_abbroff(\strtolower($timezone));
            if ($ao !== -99999) {
                $this->tzoffset = $ao;
                $this->tztype = 2;
                $this->tzname = \strtoupper($timezone);
                $this->tzid = \__mc_tz_open('UTC');
                return;
            }
            throw new DateInvalidTimeZoneException('DateTimeZone::__construct(): Unknown or bad timezone (' . $timezone . ')');
        }
        $this->tzname = $timezone;
        $this->tztype = 3;
        $this->tzid = $zid;
    }

    /** @return array<string,mixed> */
    public function __mcJson(): array
    {
        return ['timezone_type' => $this->tztype, 'timezone' => $this->tzname];
    }

    /** @return array<string,mixed> */
    public function __serialize(): array
    {
        return $this->__mcJson();
    }

    /** @param array<string,mixed> $data */
    public function __unserialize(array $data): void
    {
        if (!isset($data['timezone_type'], $data['timezone']) || !\is_int($data['timezone_type']) || !\is_string($data['timezone'])) {
            throw new Error('Invalid serialization data for DateTimeZone object');
        }
        $this->__construct($data['timezone']);
    }

    /** @param array<string,mixed> $array */
    public static function __set_state(array $array): DateTimeZone
    {
        $z = new DateTimeZone('UTC');
        $z->__unserialize($array);
        return $z;
    }

    public function getName(): string
    {
        return $this->tzname;
    }

    public function __mcId(): int
    {
        return $this->tzid;
    }

    public function __mcType(): int
    {
        return $this->tztype;
    }

    public function __mcOffset(): int
    {
        return $this->tzoffset;
    }

    public function getOffset(DateTimeInterface $datetime): int
    {
        if ($this->tztype !== 3) {
            return $this->tzoffset;
        }
        return \__mc_tz_offset($this->tzid, $datetime->getTimestamp());
    }

    /**
     * Every DST transition recorded for this zone, preceded by the state in
     * force AT $timestampBegin (php emits that leading pseudo-transition, which
     * is why its count is one higher than the number of real switches).
     *
     * The rows are assembled HERE, in the prelude, from int-returning registry
     * ops — the whole reason the registry speaks scalars.
     *
     * The return type is spelled `array<int, array<string, mixed>>` rather than
     * a bare `array`: the row values are heterogeneous, so the inner element
     * must be a genuine CELL for the caller's `$t['ts']` to read back by tag.
     * A bare `array` erases the inner element and the reads come back as raw
     * tag bits.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTransitions(int $timestampBegin = -2145916800, int $timestampEnd = 2145916800): array
    {
        /** @var array<int, array<string, mixed>> $out */
        $out = [];
        if ($this->tztype !== 3) {
            return $out;
        }
        $ty0 = \__mc_tz(8, $this->tzid, $timestampBegin);
        $out[] = [
            'ts' => $timestampBegin,
            'time' => \gmdate('Y-m-d\TH:i:sP', $timestampBegin),
            'offset' => \__mc_tz(4, $this->tzid, $ty0),
            'isdst' => \__mc_tz(5, $this->tzid, $ty0) === 1,
            'abbr' => \__mc_tz_unpackabbr(\__mc_tz(6, $this->tzid, $ty0)),
        ];
        $n = \__mc_tz(1, $this->tzid, 0);
        for ($i = 0; $i < $n; $i++) {
            $at = \__mc_tz(2, $this->tzid, $i);
            if ($at <= $timestampBegin || $at > $timestampEnd) {
                continue;
            }
            $ty = \__mc_tz(3, $this->tzid, $i);
            $out[] = [
                'ts' => $at,
                'time' => \gmdate('Y-m-d\TH:i:sP', $at),
                'offset' => \__mc_tz(4, $this->tzid, $ty),
                'isdst' => \__mc_tz(5, $this->tzid, $ty) === 1,
                'abbr' => \__mc_tz_unpackabbr(\__mc_tz(6, $this->tzid, $ty)),
            ];
        }
        return $out;
    }

    /**
     * Country and coordinates, or false for a zone with no zone.tab row.
     *
     * @return array<string, mixed>|false
     */
    public function getLocation(): array|false
    {
        if ($this->tztype !== 3) {
            return false;
        }
        return \__mc_tz_location($this->tzname);
    }

    /** @return string[] */
    public static function listIdentifiers(int $timezoneGroup = 2047, ?string $countryCode = null): array
    {
        return \timezone_identifiers_list($timezoneGroup, $countryCode);
    }
}

/**
 * A span of time. `days` is the TOTAL day count and exists only on an interval
 * produced by diff(); on a constructed one PHP reports false. It is modelled as
 * two private scalars plus a __get so the public value can be int|false without
 * a `mixed` property.
 */
#[\Manticore\Attr\Uncomparable]
class DateInterval
{
    public int $y = 0;
    public int $m = 0;
    public int $d = 0;
    public int $h = 0;
    public int $i = 0;
    public int $s = 0;
    public float $f = 0.0;
    public int $invert = 0;
    private int $daysVal = 0;
    private int $daysSet = 0;

    public function __construct(string $duration = 'PT0S')
    {
        if ($duration === '') {
            return;
        }
        $m = [];
        if (\preg_match('/^P(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?)?$/', $duration, $m) !== 1) {
            throw new DateMalformedIntervalStringException('DateInterval::__construct(): Unknown or bad format (' . $duration . ')');
        }
        // PCRE omits TRAILING non-participating groups entirely, so these must
        // be isset-guarded: reading past the last captured group walked off the
        // end of the match array (a plain SIGSEGV natively, a warning under the
        // interpreter). "P1Y" captures one group, not seven.
        $g1 = isset($m[1]) ? $m[1] : '';
        $g2 = isset($m[2]) ? $m[2] : '';
        $g3 = isset($m[3]) ? $m[3] : '';
        $g4 = isset($m[4]) ? $m[4] : '';
        $g5 = isset($m[5]) ? $m[5] : '';
        $g6 = isset($m[6]) ? $m[6] : '';
        $g7 = isset($m[7]) ? $m[7] : '';
        $this->y = $g1 === '' ? 0 : (int)$g1;
        $this->m = $g2 === '' ? 0 : (int)$g2;
        // A week count folds into days -- PHP reports P2W as d=14.
        $this->d = ($g3 === '' ? 0 : (int)$g3 * 7) + ($g4 === '' ? 0 : (int)$g4);
        $this->h = $g5 === '' ? 0 : (int)$g5;
        $this->i = $g6 === '' ? 0 : (int)$g6;
        if ($g7 !== '') {
            $this->s = (int)$g7;
            $this->f = (float)$g7 - (float)(int)$g7;
        }
    }

    public function __get(string $name): mixed
    {
        if ($name === 'days') {
            if ($this->daysSet === 1) {
                return $this->daysVal;
            }
            return false;
        }
        return null;
    }

    public function __mcSetDays(int $days): void
    {
        $this->daysVal = $days;
        $this->daysSet = 1;
    }

    /** json_encode's view: the public slots, then php's `days` and `from_string`. @return array<string,mixed> */
    public function __mcJson(): array
    {
        return ['y' => $this->y, 'm' => $this->m, 'd' => $this->d, 'h' => $this->h, 'i' => $this->i, 's' => $this->s,
            'f' => $this->f, 'invert' => $this->invert, 'days' => $this->daysSet === 1 ? $this->daysVal : false, 'from_string' => false];
    }

    public function format(string $format): string
    {
        $out = '';
        $n = \strlen($format);
        for ($k = 0; $k < $n; $k++) {
            if ($format[$k] !== '%') {
                $out = $out . $format[$k];
                continue;
            }
            $k = $k + 1;
            if ($k >= $n) {
                break;
            }
            $c = $format[$k];
            if ($c === '%') { $out = $out . '%'; }
            elseif ($c === 'y') { $out = $out . $this->y; }
            elseif ($c === 'Y') { $out = $out . \__mc_d2($this->y); }
            elseif ($c === 'm') { $out = $out . $this->m; }
            elseif ($c === 'M') { $out = $out . \__mc_d2($this->m); }
            elseif ($c === 'd') { $out = $out . $this->d; }
            elseif ($c === 'D') { $out = $out . \__mc_d2($this->d); }
            elseif ($c === 'h') { $out = $out . $this->h; }
            elseif ($c === 'H') { $out = $out . \__mc_d2($this->h); }
            elseif ($c === 'i') { $out = $out . $this->i; }
            elseif ($c === 'I') { $out = $out . \__mc_d2($this->i); }
            elseif ($c === 's') { $out = $out . $this->s; }
            elseif ($c === 'S') { $out = $out . \__mc_d2($this->s); }
            elseif ($c === 'f') { $out = $out . (int)($this->f * 1000000.0); }
            elseif ($c === 'F') { $out = $out . \str_pad((string)(int)($this->f * 1000000.0), 6, '0', \STR_PAD_LEFT); }
            elseif ($c === 'R') { $out = $out . ($this->invert === 1 ? '-' : '+'); }
            elseif ($c === 'r') { $out = $out . ($this->invert === 1 ? '-' : ''); }
            elseif ($c === 'a') { $out = $out . ($this->daysSet === 1 ? (string)$this->daysVal : '(unknown)'); }
            else { $out = $out . $c; }
        }
        return $out;
    }

    public static function createFromDateString(string $datetime): DateInterval
    {
        $iv = new DateInterval('PT0S');
        $base = 0;
        $zid = \__mc_tz_open('UTC');
        $t = \__mc_strtotime_core($datetime, $base, $zid, 0);
        if ($t === \__mc_dt_fail()) {
            return $iv;
        }
        // The difference from the epoch IS the relative span the text described.
        $days = \__mc_fdiv($t, 86400);
        $sod = $t - $days * 86400;
        $iv->d = $days;
        $iv->h = \intdiv($sod, 3600);
        $iv->i = \intdiv($sod % 3600, 60);
        $iv->s = $sod % 60;
        return $iv;
    }
}

/** A mutable date and time. */
/** The process-wide `getLastErrors()` slot both classes share: `false` = the last parse was clean. @return array<string, mixed>|false */
function __mc_dt_last_errors(int $set = 0): array|false
{
    static $last = false;
    if ($set === 1) {
        $last = false;
    } elseif ($set === 2) {
        $last = ['warning_count' => 0, 'warnings' => [], 'error_count' => 1, 'errors' => [0 => 'Unexpected data found.']];
    }
    return $last;
}

class DateTime implements DateTimeInterface
{
    #[\Manticore\Attr\CompareKey] private int $ts = 0;
    #[\Manticore\Attr\CompareKey] private int $us = 0;
    private int $zid = 0;
    private string $zname = 'UTC';
    private int $ztype = 3;
    private int $zoff = 0;

    public function __construct(string $datetime = 'now', ?DateTimeZone $timezone = null)
    {
        $this->__mcInit($datetime, $timezone);
    }

    /** The constructor's body, callable on an instance an internal factory made WITHOUT running the constructor (a subclass such as Carbon). */
    public function __mcInit(string $datetime, ?DateTimeZone $timezone): void
    {
        if ($timezone === null) {
            $this->zname = \date_default_timezone_get();
            $this->zid = \__mc_tz_open($this->zname);
            $this->ztype = 3;
            $this->zoff = 0;
        } else {
            $this->zname = $timezone->getName();
            $this->zid = $timezone->__mcId();
            $this->ztype = $timezone->__mcType();
            $this->zoff = $timezone->__mcOffset();
        }
        // An "@epoch" literal is zone-INDEPENDENT: php forces a fixed +00:00
        // zone regardless of the one passed, so 'T' reads GMT+0000 and 'e'
        // reads +00:00 rather than the constructor argument.
        if ($datetime !== '' && $datetime[0] === '@') {
            $this->zname = '+00:00';
            $this->ztype = 1;
            $this->zoff = 0;
            $this->zid = \__mc_tz_open('UTC');
        }
        $t = \__mc_strtotime_core($datetime, \time(), $this->zid, 0);
        if ($t === \__mc_dt_fail()) {
            \__mc_dt_last_errors(2);
            throw new DateMalformedStringException('DateTime::__construct(): Failed to parse time string (' . $datetime . ')');
        }
        \__mc_dt_last_errors(1);
        $this->ts = $t;
        $this->us = \__mc_dt_us(0, 0);
        // a zone written in the string wins over the argument
        $zn = \__mc_dt_str_zone($datetime);
        if ($zn !== '') {
            $tz = new DateTimeZone($zn);
            $this->zname = $tz->getName();
            $this->zid = $tz->__mcId();
            $this->ztype = $tz->__mcType();
            $this->zoff = $tz->__mcOffset();
        }
    }

    public function __mcSetZone(string $name, int $zid, int $type, int $off): void
    {
        $this->zname = $name;
        $this->zid = $zid;
        $this->ztype = $type;
        $this->zoff = $off;
    }

    public function __mcTs(): int { return $this->ts; }
    public function __mcUs(): int { return $this->us; }
    public function __mcZoneName(): string { return $this->zname; }
    public function __mcZoneType(): int { return $this->ztype; }
    public function __mcZoneOffset(): int { return $this->zoff; }
    public function __mcZoneId(): int { return $this->zid; }

    public function __mcSet(int $ts, int $us): void
    {
        $this->ts = $ts;
        $this->us = $us;
    }

    public function format(string $format): string
    {
        return \__mc_date_fmt($format, $this->ts, $this->us, $this->zid, $this->zname, $this->ztype, $this->zoff);
    }

    /** @return array<string,mixed> */
    public function __serialize(): array
    {
        return $this->__mcJson();
    }

    /** @param array<string,mixed> $data */
    public function __unserialize(array $data): void
    {
        $tz = \__mc_dt_state_zone($data, 'DateTime');
        $this->__mcSetZone($tz->getName(), $tz->__mcId(), $tz->__mcType(), $tz->__mcOffset());
        $date = (string)$data['date'];
        $this->__mcSet(\__mc_dt_state_ts($date, $tz), \__mc_dt_state_us($date));
    }

    /** @param array<string,mixed> $array */
    public static function __set_state(array $array): DateTime
    {
        $d = new DateTime('@0');
        $d->__unserialize($array);
        return $d;
    }

    /** @return array<string,mixed> */
    public function __mcJson(): array
    {
        return ['date' => $this->format('Y-m-d H:i:s.u'), 'timezone_type' => $this->ztype, 'timezone' => $this->zname];
    }

    public function getTimestamp(): int
    {
        return $this->ts;
    }

    public function setTimestamp(int $timestamp): DateTime
    {
        $this->ts = $timestamp;
        $this->us = 0;
        return $this;
    }

    public function getMicrosecond(): int
    {
        return $this->us;
    }

    public function setMicrosecond(int $microsecond): DateTime
    {
        if ($microsecond < 0 || $microsecond > 999999) {
            throw new DateRangeError('DateTime::setMicrosecond(): Argument #1 ($microsecond) must be between 0 and 999999, ' . $microsecond . ' given');
        }
        $this->us = $microsecond;
        return $this;
    }

    public function getOffset(): int
    {
        if ($this->ztype === 3) {
            return \__mc_tz_offset($this->zid, $this->ts);
        }
        return $this->zoff;
    }

    public function getTimezone(): DateTimeZone
    {
        return new DateTimeZone($this->zname);
    }

    public function setTimezone(DateTimeZone $timezone): DateTime
    {
        $this->zname = $timezone->getName();
        $this->zid = $timezone->__mcId();
        $this->ztype = $timezone->__mcType();
        $this->zoff = $timezone->__mcOffset();
        return $this;
    }

    public function setDate(int $year, int $month, int $day): DateTime
    {
        $this->ts = \__mc_dt_setdate($this->ts, $this->zid, $this->ztype, $this->zoff, $year, $month, $day);
        return $this;
    }

    public function setISODate(int $year, int $week, int $dayOfWeek = 1): DateTime
    {
        $this->ts = \__mc_dt_setisodate($this->ts, $this->zid, $this->ztype, $this->zoff, $year, $week, $dayOfWeek);
        return $this;
    }

    public function setTime(int $hour, int $minute, int $second = 0, int $microsecond = 0): DateTime
    {
        $this->ts = \__mc_dt_settime($this->ts, $this->zid, $this->ztype, $this->zoff, $hour, $minute, $second);
        $this->us = $microsecond;
        return $this;
    }

    public function modify(string $modifier): DateTime
    {
        $t = \__mc_dt_modify($this->ts, $this->zid, $this->ztype, $this->zoff, $modifier);
        if ($t === \__mc_dt_fail()) {
            throw new DateMalformedStringException('DateTime::modify(): Failed to parse time string (' . $modifier . ')');
        }
        \__mc_dt_last_errors(1);
        $this->ts = $t;
        return $this;
    }

    public function add(DateInterval $interval): DateTime
    {
        $this->ts = \__mc_dt_shift($this->ts, $this->zid, $this->ztype, $this->zoff,
            $interval->y, $interval->m, $interval->d, $interval->h, $interval->i, $interval->s,
            $interval->invert === 1 ? -1 : 1);
        return $this;
    }

    public function sub(DateInterval $interval): DateTime
    {
        $this->ts = \__mc_dt_shift($this->ts, $this->zid, $this->ztype, $this->zoff,
            $interval->y, $interval->m, $interval->d, $interval->h, $interval->i, $interval->s,
            $interval->invert === 1 ? 1 : -1);
        return $this;
    }

    public function diff(DateTimeInterface $targetObject, bool $absolute = false): DateInterval
    {
        // Assembled HERE: a DateInterval is an object, and an object must never
        // cross the stdlib boundary. The stdlib answers one int at a time.
        $b = $targetObject->getTimestamp();
        $iv = new DateInterval('PT0S');
        $iv->y = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 0);
        $iv->m = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 1);
        $iv->d = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 2);
        $iv->h = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 3);
        $iv->i = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 4);
        $iv->s = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 5);
        $iv->__mcSetDays(\__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 6));
        $iv->invert = $absolute ? 0 : \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 7);
        return $iv;
    }

    /** @return array<string, mixed>|false */
    public static function getLastErrors(): array|false
    {
        return \__mc_dt_last_errors();
    }

    public static function createFromFormat(string $format, string $datetime, ?DateTimeZone $timezone = null): DateTime|false
    {
        $d = \__mc_new_uninit(static::class);
        return \__mc_dt_init_from_format($d, $format, $datetime, $timezone) ? $d : false;
    }

    public static function createFromImmutable(DateTimeImmutable $object): DateTime
    {
        $d = \__mc_new_uninit(static::class);
        $d->__mcInit('@' . $object->getTimestamp(), new DateTimeZone($object->__mcZoneName()));
        $d->setTimezone(new DateTimeZone($object->__mcZoneName()));
        $d->__mcSet($object->getTimestamp(), $object->__mcUs());
        return $d;
    }

    public static function createFromInterface(DateTimeInterface $object): DateTime
    {
        $d = \__mc_new_uninit(static::class);
        $d->__mcInit('@' . $object->getTimestamp(), new DateTimeZone($object->__mcZoneName()));
        $d->setTimezone(new DateTimeZone($object->__mcZoneName()));
        $d->__mcSet($object->getTimestamp(), $object->__mcUs());
        return $d;
    }
}

/** An immutable date and time: every mutator returns a NEW instance. */
class DateTimeImmutable implements DateTimeInterface
{
    #[\Manticore\Attr\CompareKey] private int $ts = 0;
    #[\Manticore\Attr\CompareKey] private int $us = 0;
    private int $zid = 0;
    private string $zname = 'UTC';
    private int $ztype = 3;
    private int $zoff = 0;

    public function __construct(string $datetime = 'now', ?DateTimeZone $timezone = null)
    {
        $this->__mcInit($datetime, $timezone);
    }

    /** The constructor's body, callable on an instance an internal factory made WITHOUT running the constructor (a subclass such as Carbon). */
    public function __mcInit(string $datetime, ?DateTimeZone $timezone): void
    {
        if ($timezone === null) {
            $this->zname = \date_default_timezone_get();
            $this->zid = \__mc_tz_open($this->zname);
            $this->ztype = 3;
            $this->zoff = 0;
        } else {
            $this->zname = $timezone->getName();
            $this->zid = $timezone->__mcId();
            $this->ztype = $timezone->__mcType();
            $this->zoff = $timezone->__mcOffset();
        }
        // An "@epoch" literal is zone-INDEPENDENT: php forces a fixed +00:00
        // zone regardless of the one passed, so 'T' reads GMT+0000 and 'e'
        // reads +00:00 rather than the constructor argument.
        if ($datetime !== '' && $datetime[0] === '@') {
            $this->zname = '+00:00';
            $this->ztype = 1;
            $this->zoff = 0;
            $this->zid = \__mc_tz_open('UTC');
        }
        $t = \__mc_strtotime_core($datetime, \time(), $this->zid, 0);
        if ($t === \__mc_dt_fail()) {
            \__mc_dt_last_errors(2);
            throw new DateMalformedStringException('DateTimeImmutable::__construct(): Failed to parse time string (' . $datetime . ')');
        }
        \__mc_dt_last_errors(1);
        $this->ts = $t;
        $this->us = \__mc_dt_us(0, 0);
        // a zone written in the string wins over the argument
        $zn = \__mc_dt_str_zone($datetime);
        if ($zn !== '') {
            $tz = new DateTimeZone($zn);
            $this->zname = $tz->getName();
            $this->zid = $tz->__mcId();
            $this->ztype = $tz->__mcType();
            $this->zoff = $tz->__mcOffset();
        }
    }

    public function __mcTs(): int { return $this->ts; }
    public function __mcUs(): int { return $this->us; }
    public function __mcZoneName(): string { return $this->zname; }
    public function __mcZoneType(): int { return $this->ztype; }
    public function __mcZoneOffset(): int { return $this->zoff; }
    public function __mcZoneId(): int { return $this->zid; }

    public function __mcSet(int $ts, int $us): void
    {
        $this->ts = $ts;
        $this->us = $us;
    }

    public function format(string $format): string
    {
        return \__mc_date_fmt($format, $this->ts, $this->us, $this->zid, $this->zname, $this->ztype, $this->zoff);
    }

    /** @return array<string,mixed> */
    public function __serialize(): array
    {
        return $this->__mcJson();
    }

    /** @param array<string,mixed> $data */
    public function __unserialize(array $data): void
    {
        $tz = \__mc_dt_state_zone($data, 'DateTimeImmutable');
        $this->__mcSetZone($tz->getName(), $tz->__mcId(), $tz->__mcType(), $tz->__mcOffset());
        $date = (string)$data['date'];
        $this->__mcSet(\__mc_dt_state_ts($date, $tz), \__mc_dt_state_us($date));
    }

    /** @param array<string,mixed> $array */
    public static function __set_state(array $array): DateTimeImmutable
    {
        $d = new DateTimeImmutable('@0');
        $d->__unserialize($array);
        return $d;
    }

    /** @return array<string,mixed> */
    public function __mcJson(): array
    {
        return ['date' => $this->format('Y-m-d H:i:s.u'), 'timezone_type' => $this->ztype, 'timezone' => $this->zname];
    }

    public function getTimestamp(): int
    {
        return $this->ts;
    }

    public function setTimestamp(int $timestamp): DateTimeImmutable
    {
        $c = clone $this;
        $c->__mcSet($timestamp, 0);
        return $c;
    }

    public function getMicrosecond(): int
    {
        return $this->us;
    }

    public function setMicrosecond(int $microsecond): DateTimeImmutable
    {
        if ($microsecond < 0 || $microsecond > 999999) {
            throw new DateRangeError('DateTimeImmutable::setMicrosecond(): Argument #1 ($microsecond) must be between 0 and 999999, ' . $microsecond . ' given');
        }
        $c = clone $this;
        $c->__mcSet($this->ts, $microsecond);
        return $c;
    }

    public function getOffset(): int
    {
        if ($this->ztype === 3) {
            return \__mc_tz_offset($this->zid, $this->ts);
        }
        return $this->zoff;
    }

    public function getTimezone(): DateTimeZone
    {
        return new DateTimeZone($this->zname);
    }

    public function setTimezone(DateTimeZone $timezone): DateTimeImmutable
    {
        $c = clone $this;
        $c->__mcSetZone($timezone->getName(), $timezone->__mcId(), $timezone->__mcType(), $timezone->__mcOffset());
        return $c;
    }

    public function __mcSetZone(string $name, int $zid, int $type, int $off): void
    {
        $this->zname = $name;
        $this->zid = $zid;
        $this->ztype = $type;
        $this->zoff = $off;
    }

    public function setDate(int $year, int $month, int $day): DateTimeImmutable
    {
        $c = clone $this;
        $c->__mcSet(\__mc_dt_setdate($this->ts, $this->zid, $this->ztype, $this->zoff, $year, $month, $day), $this->us);
        return $c;
    }

    public function setISODate(int $year, int $week, int $dayOfWeek = 1): DateTimeImmutable
    {
        $c = clone $this;
        $c->__mcSet(\__mc_dt_setisodate($this->ts, $this->zid, $this->ztype, $this->zoff, $year, $week, $dayOfWeek), $this->us);
        return $c;
    }

    public function setTime(int $hour, int $minute, int $second = 0, int $microsecond = 0): DateTimeImmutable
    {
        $c = clone $this;
        $c->__mcSet(\__mc_dt_settime($this->ts, $this->zid, $this->ztype, $this->zoff, $hour, $minute, $second), $microsecond);
        return $c;
    }

    public function modify(string $modifier): DateTimeImmutable
    {
        $t = \__mc_dt_modify($this->ts, $this->zid, $this->ztype, $this->zoff, $modifier);
        if ($t === \__mc_dt_fail()) {
            throw new DateMalformedStringException('DateTimeImmutable::modify(): Failed to parse time string (' . $modifier . ')');
        }
        $c = clone $this;
        $c->__mcSet($t, $this->us);
        return $c;
    }

    public function add(DateInterval $interval): DateTimeImmutable
    {
        $c = clone $this;
        $c->__mcSet(\__mc_dt_shift($this->ts, $this->zid, $this->ztype, $this->zoff,
            $interval->y, $interval->m, $interval->d, $interval->h, $interval->i, $interval->s,
            $interval->invert === 1 ? -1 : 1), $this->us);
        return $c;
    }

    public function sub(DateInterval $interval): DateTimeImmutable
    {
        $c = clone $this;
        $c->__mcSet(\__mc_dt_shift($this->ts, $this->zid, $this->ztype, $this->zoff,
            $interval->y, $interval->m, $interval->d, $interval->h, $interval->i, $interval->s,
            $interval->invert === 1 ? 1 : -1), $this->us);
        return $c;
    }

    public function diff(DateTimeInterface $targetObject, bool $absolute = false): DateInterval
    {
        // Assembled HERE: a DateInterval is an object, and an object must never
        // cross the stdlib boundary. The stdlib answers one int at a time.
        $b = $targetObject->getTimestamp();
        $iv = new DateInterval('PT0S');
        $iv->y = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 0);
        $iv->m = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 1);
        $iv->d = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 2);
        $iv->h = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 3);
        $iv->i = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 4);
        $iv->s = \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 5);
        $iv->__mcSetDays(\__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 6));
        $iv->invert = $absolute ? 0 : \__mc_dt_diff($this->ts, $b, $this->zid, $this->ztype, $this->zoff, 7);
        return $iv;
    }

    /** @return array<string, mixed>|false */
    public static function getLastErrors(): array|false
    {
        return \__mc_dt_last_errors();
    }

    public static function createFromFormat(string $format, string $datetime, ?DateTimeZone $timezone = null): DateTimeImmutable|false
    {
        $d = \__mc_new_uninit(static::class);
        return \__mc_dt_init_from_format($d, $format, $datetime, $timezone) ? $d : false;
    }

    public static function createFromMutable(DateTime $object): DateTimeImmutable
    {
        $d = \__mc_new_uninit(static::class);
        $d->__mcInit('@' . $object->getTimestamp(), new DateTimeZone($object->__mcZoneName()));
        $d->__mcSetZone($object->__mcZoneName(), \__mc_tz_open($object->__mcZoneName()), $object->__mcZoneType(), $object->__mcZoneOffset());
        $d->__mcSet($object->getTimestamp(), $object->__mcUs());
        return $d;
    }

    public static function createFromInterface(DateTimeInterface $object): DateTimeImmutable
    {
        $d = \__mc_new_uninit(static::class);
        $d->__mcInit('@' . $object->getTimestamp(), new DateTimeZone($object->__mcZoneName()));
        $d->__mcSetZone($object->__mcZoneName(), \__mc_tz_open($object->__mcZoneName()), $object->__mcZoneType(), $object->__mcZoneOffset());
        $d->__mcSet($object->getTimestamp(), $object->__mcUs());
        return $d;
    }
}

/**
 * A recurring interval.
 *
 * Implements Iterator DIRECTLY rather than yielding DateTime objects from a
 * Generator. A generator hands its value back through the uniform closure ABI,
 * which boxes scalars and passes objects raw; a yielded DateTime came back
 * erased and `->format()` on it returned an integer. Iterator's `current()`
 * has a CONCRETE return type, so nothing is erased. (Generators themselves are
 * fine — it is objects crossing that boundary that are not.)
 */
class DatePeriod implements Iterator
{
    public const EXCLUDE_START_DATE = 1;
    public const INCLUDE_END_DATE = 2;

    private int $startTs = 0;
    private int $endTs = 0;
    private int $recurrences = 0;
    private int $useEnd = 0;
    private int $options = 0;
    private string $zname = 'UTC';
    private int $ivY = 0;
    private int $ivM = 0;
    private int $ivD = 0;
    private int $ivH = 0;
    private int $ivI = 0;
    private int $ivS = 0;

    public function __construct(DateTimeInterface $start, DateInterval $interval, DateTimeInterface|int $end, int $options = 0)
    {
        $this->startTs = $start->getTimestamp();
        $this->zname = $start->__mcZoneName();
        $this->ivY = $interval->y;
        $this->ivM = $interval->m;
        $this->ivD = $interval->d;
        $this->ivH = $interval->h;
        $this->ivI = $interval->i;
        $this->ivS = $interval->s;
        $this->options = $options;
        // is_int FIRST: `$end instanceof DateTimeInterface` with an int operand
        // answered true against an INTERFACE, which sent a recurrence count
        // down the end-date path and produced an empty period.
        if (\is_int($end)) {
            $this->recurrences = $end;
            $this->useEnd = 0;
        } else {
            $this->endTs = $end->getTimestamp();
            $this->useEnd = 1;
        }
    }

    private int $curTs = 0;
    private int $idx = 0;
    private int $step = 0;

    private function advance(): void
    {
        $this->curTs = \__mc_dt_shift($this->curTs, \__mc_tz_open($this->zname), 3, 0,
            $this->ivY, $this->ivM, $this->ivD, $this->ivH, $this->ivI, $this->ivS, 1);
        $this->step = $this->step + 1;
    }

    public function rewind(): void
    {
        $this->curTs = $this->startTs;
        $this->idx = 0;
        $this->step = 0;
        if (($this->options & 1) === 1) {
            $this->advance();
        }
    }

    public function valid(): bool
    {
        if ($this->useEnd === 1) {
            return $this->curTs < $this->endTs;
        }
        return $this->step <= $this->recurrences;
    }

    public function current(): DateTime
    {
        $d = new DateTime('@' . $this->curTs, new DateTimeZone($this->zname));
        return $d->setTimezone(new DateTimeZone($this->zname));
    }

    public function key(): int
    {
        return $this->idx;
    }

    public function next(): void
    {
        $this->advance();
        $this->idx = $this->idx + 1;
    }

    public function getStartDate(): DateTimeInterface
    {
        return new DateTime('@' . $this->startTs, new DateTimeZone($this->zname));
    }

    /** NULL when the period was built with a recurrence COUNT — php's own rule,
     *  and the discriminator symfony/var-dumper's DateCaster branches on. */
    public function getEndDate(): ?DateTimeInterface
    {
        if ($this->useEnd !== 1) { return null; }
        return new DateTime('@' . $this->endTs, new DateTimeZone($this->zname));
    }

    /** NULL when the period was built with an END DATE — the mirror of
     *  {@see getEndDate}. */
    public function getRecurrences(): ?int
    {
        if ($this->useEnd === 1) { return null; }
        return $this->recurrences;
    }

    /**
     * The interval, rebuilt from the six fields the constructor unpacked. php
     * hands back a DateInterval whose `days` is false and `invert` 0, which an
     * ISO spec round-trip reproduces exactly — the constructor never records a
     * negative or day-resolved interval.
     */
    public function getDateInterval(): DateInterval
    {
        $spec = 'P' . (string)$this->ivY . 'Y' . (string)$this->ivM . 'M'
              . (string)$this->ivD . 'DT' . (string)$this->ivH . 'H'
              . (string)$this->ivI . 'M' . (string)$this->ivS . 'S';
        return new DateInterval($spec);
    }
}

// ---------------------------------------------------------------------------
// Procedural aliases.
//
// These live in the PRELUDE, beside the classes, and NOT in the stdlib: a
// stdlib signature naming DateTimeZone / DateTimeInterface would pull the class
// into the .sig, and a class in the .sig has to be registered in every module —
// exactly what forces \Resource to be unconditional. Main.php's gate therefore
// also fires on a CALL to any of these, not only on a class MENTION.
// ---------------------------------------------------------------------------

function date_create(string $datetime = 'now', ?DateTimeZone $timezone = null): DateTime|false
{
    return new DateTime($datetime, $timezone);
}

function date_create_immutable(string $datetime = 'now', ?DateTimeZone $timezone = null): DateTimeImmutable|false
{
    return new DateTimeImmutable($datetime, $timezone);
}

function date_create_from_format(string $format, string $datetime, ?DateTimeZone $timezone = null): DateTime|false
{
    return DateTime::createFromFormat($format, $datetime, $timezone);
}

function date_create_immutable_from_format(string $format, string $datetime, ?DateTimeZone $timezone = null): DateTimeImmutable|false
{
    return DateTimeImmutable::createFromFormat($format, $datetime, $timezone);
}

function date_format(DateTimeInterface $object, string $format): string
{
    return $object->format($format);
}

function date_timestamp_get(DateTimeInterface $object): int
{
    return $object->getTimestamp();
}

function date_timestamp_set(DateTime $object, int $timestamp): DateTime
{
    return $object->setTimestamp($timestamp);
}

function date_offset_get(DateTimeInterface $object): int
{
    return $object->getOffset();
}

function date_timezone_get(DateTimeInterface $object): DateTimeZone
{
    return $object->getTimezone();
}

function date_timezone_set(DateTime $object, DateTimeZone $timezone): DateTime
{
    return $object->setTimezone($timezone);
}

function date_modify(DateTime $object, string $modifier): DateTime
{
    return $object->modify($modifier);
}

function date_add(DateTime $object, DateInterval $interval): DateTime
{
    return $object->add($interval);
}

function date_sub(DateTime $object, DateInterval $interval): DateTime
{
    return $object->sub($interval);
}

function date_diff(DateTimeInterface $baseObject, DateTimeInterface $targetObject, bool $absolute = false): DateInterval
{
    return $baseObject->diff($targetObject, $absolute);
}

function date_date_set(DateTime $object, int $year, int $month, int $day): DateTime
{
    return $object->setDate($year, $month, $day);
}

function date_time_set(DateTime $object, int $hour, int $minute, int $second = 0, int $microsecond = 0): DateTime
{
    return $object->setTime($hour, $minute, $second, $microsecond);
}

function date_isodate_set(DateTime $object, int $year, int $week, int $dayOfWeek = 1): DateTime
{
    return $object->setISODate($year, $week, $dayOfWeek);
}

function date_interval_format(DateInterval $object, string $format): string
{
    return $object->format($format);
}

function date_interval_create_from_date_string(string $datetime): DateInterval
{
    return DateInterval::createFromDateString($datetime);
}

function timezone_open(string $timezone): DateTimeZone|false
{
    return new DateTimeZone($timezone);
}

function timezone_name_get(DateTimeZone $object): string
{
    return $object->getName();
}

function timezone_offset_get(DateTimeZone $object, DateTimeInterface $datetime): int
{
    return $object->getOffset($datetime);
}

function timezone_transitions_get(DateTimeZone $object, int $timestampBegin = -2145916800, int $timestampEnd = 2145916800): array
{
    return $object->getTransitions($timestampBegin, $timestampEnd);
}

function timezone_location_get(DateTimeZone $object): array|false
{
    return $object->getLocation();
}

/**
 * The row date_parse() and date_parse_from_format() both return.
 *
 * Built HERE, in the prelude, for the same reason getTransitions' rows are: the
 * values are heterogeneous (int|false, float|false, bool, nested arrays), so
 * the array must be a genuine cell-element one that the caller reads back by
 * tag. A stdlib function could not return this shape — the parser rejects a
 * generic in a return position, so the .sig would carry a bare `array` and the
 * inner elements would erase.
 *
 * An unset field is `false`, exactly as php reports it.
 *
 * @return array<string, mixed>
 */
function __mc_date_parse_row(bool $ok): array
{
    $UN = -99999;
    if (!$ok) {
        return ['year' => false, 'month' => false, 'day' => false,
            'hour' => false, 'minute' => false, 'second' => false, 'fraction' => false,
            'warning_count' => 0, 'warnings' => [], 'error_count' => 1, 'errors' => [],
            'is_localtime' => false];
    }
    $y = \__mc_dt_slot(0);
    $mo = \__mc_dt_slot(1);
    $d = \__mc_dt_slot(2);
    $h = \__mc_dt_slot(3);
    $mi = \__mc_dt_slot(4);
    $s = \__mc_dt_slot(5);
    $us = \__mc_dt_slot(6);
    return [
        'year' => $y === $UN ? false : $y,
        'month' => $mo === $UN ? false : $mo,
        'day' => $d === $UN ? false : $d,
        'hour' => $h === $UN ? false : $h,
        'minute' => $mi === $UN ? false : $mi,
        'second' => $s === $UN ? false : $s,
        'fraction' => $h === $UN ? false : (float)$us / 1000000.0,
        'warning_count' => 0,
        'warnings' => [],
        'error_count' => 0,
        'errors' => [],
        'is_localtime' => \__mc_dt_slot(8) === 1,
    ];
}

/**
 * Parse a datetime string into its components, without applying them to any
 * base instant.
 *
 * @return array<string, mixed>
 */
function date_parse(string $datetime): array
{
    $t = \__mc_strtotime_core($datetime, 0, \__mc_tz_open('UTC'), 1);
    return \__mc_date_parse_row($t !== \__mc_dt_fail());
}

/**
 * Parse a datetime string according to an explicit format.
 *
 * @return array<string, mixed>
 */
/**
 * createFromFormat's object half: a zone written in the string (`P`/`O`/`p`, `Z`,
 * an epoch) becomes the object's zone; otherwise the fields are wall-clock time
 * in `$timezone`, or the default zone. Microseconds carry over.
 */
function __mc_dt_init_from_format(DateTime|DateTimeImmutable $d, string $format, string $datetime, ?DateTimeZone $timezone): bool
{
    $t = \__mc_dt_from_format($format, $datetime);
    if ($t === \__mc_dt_fail()) {
        \__mc_dt_last_errors(2);
        return false;
    }
    \__mc_dt_last_errors(1);
    $us = \__mc_dt_us(0, 0);
    if (\__mc_dt_slot(8) === 1) {
        $o = \__mc_dt_slot(7);
        $a = $o < 0 ? -$o : $o;
        $tz = new DateTimeZone(($o < 0 ? '-' : '+') . \sprintf('%02d:%02d', \intdiv($a, 3600), \intdiv($a % 3600, 60)));
    } else {
        $tz = $timezone ?? new DateTimeZone(\date_default_timezone_get());
        $t = \__mc_dt_utc($t, $tz->__mcId(), $tz->__mcType(), $tz->__mcOffset());
    }
    $d->__mcSetZone($tz->getName(), $tz->__mcId(), $tz->__mcType(), $tz->__mcOffset());
    $d->__mcSet($t, $us);
    return true;
}

function date_parse_from_format(string $format, string $datetime): array
{
    $t = \__mc_dt_from_format($format, $datetime);
    return \__mc_date_parse_row($t !== \__mc_dt_fail());
}
