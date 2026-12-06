<?php
// `$v = $r = &$s->getUsageIndex()`: a by-ref binding inside a chained assignment (ProfilerListener)
final class Session {
    private int $usageIndex = 0;
    public function &getUsageIndex(): int { return $this->usageIndex; }
    public function idx(): int { return $this->usageIndex; }
}
function respond(?Session $session): void {
    if ($session instanceof Session) {
        $usageIndexValue = $usageIndexReference = &$session->getUsageIndex();
        $usageIndexReference = \PHP_INT_MIN;
    }
    try {
        echo "collect ", $session?->idx(), "\n";
    } finally {
        if ($session instanceof Session) {
            $usageIndexReference = $usageIndexValue;
        }
    }
    echo $session?->idx(), "\n";
}
respond(new Session()); respond(null);
