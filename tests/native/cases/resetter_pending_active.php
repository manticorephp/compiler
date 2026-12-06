<?php
// The pending / active reset walk of examples/symfony-app FastServicesResetter: services built by a later request
// are picked up by the next reset, built ones are reset every time in first-seen order, a failing reset does not
// stop the others (first throwable rethrown), '?' methods are skipped when absent.
class Box {
    /** @var array<string, object> */
    public array $services = [];
    public function initialized(string $id): bool { return isset($this->services[$id]); }
    public function get(string $id): object { return $this->services[$id]; }
}
class Svc {
    public int $n = 0;
    public function __construct(public string $name, public bool $fail = false) {}
    public function reset(): void { echo "reset {$this->name}\n"; $this->n++; if ($this->fail) { throw new RuntimeException("boom {$this->name}"); } }
}
class Resetter {
    /** @var array<string, string|string[]> */
    private array $pending;
    /** @var array<string, object> */
    private array $active = [];
    public function __construct(private array $byId, private Box $c) { $this->pending = $byId; }
    public function reset(): void {
        $throwable = null;
        if ($this->pending !== []) {
            $built = [];
            foreach ($this->pending as $id => $_) {
                if ($this->c->initialized($id)) { $built[] = $id; }
            }
            foreach ($built as $id) {
                $this->active[$id] = $this->c->get($id);
                unset($this->pending[$id]);
            }
        }
        foreach ($this->active as $id => $service) {
            foreach ((array)$this->byId[$id] as $m) {
                if ('?' === $m[0] && !method_exists($service, $m = substr($m, 1))) { continue; }
                try { $service->$m(); } catch (Throwable $e) { $throwable ??= $e; }
            }
        }
        if (null !== $throwable) { throw $throwable; }
    }
}
$box = new Box();
$r = new Resetter(['a' => 'reset', 'b' => ['reset', '?missing'], 'c' => 'reset', 'd' => '?nothing'], $box);
$r->reset();
echo "-- 1\n";
$box->services['b'] = new Svc('b');
$r->reset();
echo "-- 2\n";
$box->services['a'] = new Svc('a', true);
$box->services['d'] = new Svc('d');
try { $r->reset(); } catch (RuntimeException $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo "-- 3\n";
$box->services['c'] = new Svc('c', true);
try { $r->reset(); } catch (RuntimeException $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo $box->services['a']->n, $box->services['b']->n, $box->services['c']->n, $box->services['d']->n, "\n";
