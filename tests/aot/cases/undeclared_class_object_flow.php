<?php
// @allow-undefined-traps
// an object of a class nothing declares (an uninstalled package's `AccessDecision`) built, returned, read and tested: the
// `new` is php's Error, what would follow is dead
class Helper {
    public bool $has = false;
    public function getAccessDecision(mixed $attribute): Missing\AccessDecision
    {
        if (!$this->has) { throw new \LogicException('The SecurityBundle is not registered.'); }
        $d = new Missing\AccessDecision();
        $d->isGranted = $attribute === 'yes';
        return $d;
    }
    public function deny(mixed $attribute, string $message = 'Access Denied.'): void
    {
        $d = $this->getAccessDecision($attribute);
        $isGranted = $d->isGranted;
        if (!$isGranted) {
            throw new RuntimeException(2 > \func_num_args() && $d ? $d->getMessage() : $message);
        }
    }
}
$h = new Helper;
try { $h->deny('x'); } catch (LogicException $e) { echo $e->getMessage(), "\n"; }
$h->has = true;
try { $h->deny('x'); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
