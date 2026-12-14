<?php
final class OH { /** @return never */ public static function strict(string $c, string $n): void { throw new \Error("Call to undefined method $c::$n()"); } }
class Html {
    public string $t = '';
    public function setText(string $s): static { $this->t = $s; return $this; }
    public function setHtml(string $s): static { $this->t = "h$s"; return $this; }
    final public static function __callStatic(string $name, array $args): static {
        return match ($name) {
            'text' => (new static)->setText(...$args),
            'html' => (new static)->setHtml(...$args),
            default => OH::strict(static::class, $name),
        };
    }
}
function f(Html $h): string { return $h->t; }
echo f(Html::text('x')), f(Html::html('y')), "\n";
try { Html::zz(); } catch (\Error $e) { echo $e->getMessage(), "\n"; }
