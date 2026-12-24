<?php

// PHP 8.6 Time\Duration (ext/date). DEMAND-GATED (Main.php) on the `Time` qualifier.
// A duration is a magnitude plus a sign; its magnitude fits in int64 nanoseconds.
// `== < > <=>` compare the signed value: __mcCompareView is the compare handler.
namespace Time {

    class TimeException extends \Exception {}

    final readonly class Duration
    {
        public int $seconds;
        public int $nanoseconds;
        public bool $negative;

        private function __construct() {}

        public function __unserialize(array $data): void
        {
            $s = $data['seconds'] ?? null;
            $n = $data['nanoseconds'] ?? null;
            $neg = $data['negative'] ?? null;
            if (\count($data) !== 3 || !\is_int($s) || !\is_int($n) || !\is_bool($neg)
                || $s < 0 || $s > 9223372035 || $n < 0 || $n > 999999999 || ($neg && $s === 0 && $n === 0)) {
                throw new \Exception('Invalid serialization data for Time\Duration object');
            }
            $this->seconds = $s;
            $this->nanoseconds = $n;
            $this->negative = $neg;
        }

        public static function fromSeconds(int $seconds, int $nanoseconds = 0): Duration
        {
            if ($seconds < 0) { self::__mcNegative('fromSeconds', 1, 'seconds'); }
            if ($nanoseconds < 0) { self::__mcNegative('fromSeconds', 2, 'nanoseconds'); }
            if ($nanoseconds > 999999999) {
                throw new \ValueError('Time\Duration::fromSeconds(): Argument #2 ($nanoseconds) must be less than 1_000_000_000');
            }
            if ($seconds > 9223372035) { self::__mcRange(); }
            return self::__mcOf($seconds * 1000000000 + $nanoseconds);
        }

        public static function fromNanoseconds(int $nanoseconds): Duration
        {
            return self::__mcUnit('fromNanoseconds', 'nanoseconds', $nanoseconds, 1);
        }

        public static function fromMicroseconds(int $microseconds): Duration
        {
            return self::__mcUnit('fromMicroseconds', 'microseconds', $microseconds, 1000);
        }

        public static function fromMilliseconds(int $milliseconds): Duration
        {
            return self::__mcUnit('fromMilliseconds', 'milliseconds', $milliseconds, 1000000);
        }

        public static function fromMinutes(int $minutes): Duration
        {
            return self::__mcUnit('fromMinutes', 'minutes', $minutes, 60000000000);
        }

        public static function fromHours(int $hours): Duration
        {
            return self::__mcUnit('fromHours', 'hours', $hours, 3600000000000);
        }

        public static function fromIso8601DurationString(string $specification): Duration
        {
            $spec = \trim($specification, " \t\n\r\x0b\x0c,");
            // ponytail: timelib's `PT1S/...` tail and `R5/...` recurrence forms are rejected as unparsable.
            if (\preg_match('/^P(?=\d|T\d)(?:(\d{1,12})Y)?(?:(\d{1,12})M)?(?:(\d{1,12})W)?(?:(\d{1,12})D)?(?:T(?=\d)(?:(\d{1,12})H)?(?:(\d{1,12})M)?(?:(\d{1,12})S)?)?$/D', $spec, $m) !== 1
                && \preg_match('/^P(\d{4})-(0\d|1[0-2])-([0-2]\d|3[01])()T([01]\d|2[0-4]):([0-5]\d):([0-5]\d)$/D', $spec, $m) !== 1) {
                throw new TimeException('The ISO 8601 duration string could not be parsed');
            }
            if ((int) ($m[1] ?? 0) !== 0 || (int) ($m[2] ?? 0) !== 0 || (int) ($m[3] ?? 0) !== 0 || (int) ($m[4] ?? 0) !== 0) {
                throw new TimeException('The ISO 8601 duration string may only contain the time (T) aspect');
            }
            $s = (int) ($m[5] ?? 0) * 3600 + (int) ($m[6] ?? 0) * 60 + (int) ($m[7] ?? 0);
            if ($s > 9223372035) { self::__mcRange(); }
            return self::__mcOf($s * 1000000000);
        }

        public function negate(): Duration
        {
            return self::__mcOf(-$this->__mcNanos());
        }

        public function absolute(): Duration
        {
            return self::__mcOf($this->seconds * 1000000000 + $this->nanoseconds);
        }

        public function add(Duration $duration): Duration
        {
            return self::__mcSum($this->__mcNanos(), $duration->__mcNanos());
        }

        public function sub(Duration $duration): Duration
        {
            return self::__mcSum($this->__mcNanos(), -$duration->__mcNanos());
        }

        public function multiplyBy(int $factor): Duration
        {
            if ($factor < 0) { self::__mcNegative('multiplyBy', 1, 'factor'); }
            $n = $this->__mcNanos();
            $abs = $n < 0 ? -$n : $n;
            if ($abs !== 0 && $factor > \intdiv(9223372035999999999, $abs)) {
                // php: past 2^64 seconds the arithmetic itself overflows.
                if (\bccomp(\bcmul((string) $abs, (string) $factor), '18446744073709551616000000000') >= 0) {
                    throw new TimeException('Failed to create a Time\Duration: Integer Overflow');
                }
                self::__mcRange();
            }
            return self::__mcOf($n * $factor);
        }

        public function divideBy(int $divisor): Duration
        {
            if ($divisor < 0) { self::__mcNegative('divideBy', 1, 'divisor'); }
            if ($divisor === 0) { throw new \DivisionByZeroError('Division by zero'); }
            return self::__mcOf(\intdiv($this->__mcNanos(), $divisor));
        }

        public static function compare(Duration $a, Duration $b): int
        {
            return $a->__mcNanos() <=> $b->__mcNanos();
        }

        /** @return array<string, int> */
        private function __mcCompareView(): array
        {
            return $this->negative
                ? ['seconds' => -$this->seconds, 'nanoseconds' => -$this->nanoseconds]
                : ['seconds' => $this->seconds, 'nanoseconds' => $this->nanoseconds];
        }

        private function __mcNanos(): int
        {
            $n = $this->seconds * 1000000000 + $this->nanoseconds;
            return $this->negative ? -$n : $n;
        }

        private static function __mcOf(int $nanos): Duration
        {
            $d = new Duration();
            $abs = $nanos < 0 ? -$nanos : $nanos;
            $d->seconds = \intdiv($abs, 1000000000);
            $d->nanoseconds = $abs % 1000000000;
            $d->negative = $nanos < 0;
            return $d;
        }

        private static function __mcSum(int $a, int $b): Duration
        {
            if (($b > 0 && $a > 9223372035999999999 - $b) || ($b < 0 && $a < -9223372035999999999 - $b)) {
                self::__mcRange();
            }
            return self::__mcOf($a + $b);
        }

        private static function __mcUnit(string $method, string $arg, int $value, int $unit): Duration
        {
            if ($value < 0) { self::__mcNegative($method, 1, $arg); }
            if ($value > \intdiv(9223372035999999999, $unit)) { self::__mcRange(); }
            return self::__mcOf($value * $unit);
        }

        private static function __mcNegative(string $method, int $num, string $arg): never
        {
            throw new \ValueError("Time\\Duration::$method(): Argument #$num (\$$arg) must be greater than or equal to 0");
        }

        private static function __mcRange(): never
        {
            throw new TimeException('The maximum representable range is 9_223_372_035 seconds (roughly 292 years)');
        }
    }
}
