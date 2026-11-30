<?php
final class Msg { public static function create(int $n): ?self { return $n > 0 ? new self() : null; } }
class Disp
{
    public function __construct(private \Missing\Bus $bus) {}
    public function run(int $n, bool &$save, ?\Closure $logger = null): mixed
    {
        if (null === $message = Msg::create($n)) {
            return 'none';
        }
        $envelope = $this->bus->dispatch($message);
        if ($envelope->last(\Missing\Stamp::class)) {
            return 'handled';
        }
        $save = false;
        return 'sent';
    }
}
if ($argc > 5) { $s = true; echo (new Disp(unserialize($argv[1])))->run(1, $s); }
echo "ok\n";
