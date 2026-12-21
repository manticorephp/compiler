<?php
// A $$name read whose candidates include a catch variable no live path stores (Carbon CarbonInterval::__construct): read as its null object.
class I {
    public $y = 0; public $s = 0;
    public function __construct($years = null, $seconds = null) {
        try {
            if ($years === 'x') { throw new RuntimeException('first'); }
        } catch (Throwable $exception) {
            try {
                if ($seconds === 'y') { throw new OutOfRangeException('second'); }
                throw new LogicException('third');
            } catch (Throwable $secondException) {
                throw $secondException instanceof OutOfRangeException ? $secondException : $exception;
            }
        }
        foreach (['years', 'seconds'] as $unit) {
            $value = $$unit;
            if ($value !== null) { echo "$unit=$value\n"; }
        }
    }
}
new I(1, 2);
foreach ([['x', 'y'], ['x', 'z']] as [$a, $b]) { try { new I($a, $b); } catch (Throwable $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; } }
