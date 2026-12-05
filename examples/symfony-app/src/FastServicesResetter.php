<?php

namespace App;

use Symfony\Component\DependencyInjection\Container;
use ProxyManager\Proxy\LazyLoadingInterface;
use Symfony\Component\DependencyInjection\ServicesResetter;
use Symfony\Component\VarExporter\LazyObjectInterface;

/**
 * ServicesResetter that does not walk every resettable id on each request.
 *
 * The stock resetter iterates a generator over all `kernel.reset` services, and for each one that is not yet
 * built asks the container (`doGet` -> `Container::make`) just to learn it is uninitialized: the whole of
 * `Kernel::boot()` per request. A compiled container only gains instances (a service is created once, `set()`
 * on a compiled container is refused for anything but synthetic ids), so an id seen initialized stays so: its
 * instance is kept in `$active`, and only the ids still `$pending` are tested (one `initialized()` lookup each).
 * A service built by a later request is picked up by the next reset, as before.
 */
final class FastServicesResetter extends ServicesResetter
{
    /** @var array<string, string|string[]> id => reset method(s) of the services not built yet */
    private array $pending;
    /** @var array<string, object> id => instance, in the order the services were first seen */
    private array $active = [];

    /**
     * @param array<string, string|string[]> $resetMethods
     */
    public function __construct(
        \Traversable $resettableServices,
        private array $byId,
        private ?\WeakMap $weak = null,
        private ?Container $container = null,
    ) {
        parent::__construct($resettableServices, $byId, $weak);
        $this->pending = $byId;
    }

    public function reset(): void
    {
        $throwable = null;

        if ($this->pending !== []) {
            $built = [];
            foreach ($this->pending as $id => $_) {
                if ($this->container->initialized($id)) {
                    $built[] = $id;
                }
            }
            foreach ($built as $id) {
                $this->active[$id] = $this->container->get($id);
                unset($this->pending[$id]);
            }
        }

        foreach ($this->active as $id => $service) {
            $this->resetOne($service, (array) $this->byId[$id], $throwable);
        }

        if (null !== $this->weak) {
            foreach ($this->weak as $service => $methods) {
                $this->resetOne($service, $methods, $throwable);
            }
        }

        if (null !== $throwable) {
            throw $throwable;
        }
    }

    private function resetOne(object $service, array $methods, ?\Throwable &$throwable = null): void
    {
        if ($service instanceof LazyObjectInterface && !$service->isLazyObjectInitialized(true)) {
            return;
        }
        if ($service instanceof LazyLoadingInterface && !$service->isProxyInitialized()) {
            return;
        }
        if ((new \ReflectionClass($service))->isUninitializedLazyObject($service)) {
            return;
        }

        foreach ($methods as $resetMethod) {
            if ('?' === $resetMethod[0] && !method_exists($service, $resetMethod = substr($resetMethod, 1))) {
                continue;
            }

            try {
                $service->$resetMethod();
            } catch (\Throwable $e) {
                $throwable ??= $e;
            }
        }
    }
}
