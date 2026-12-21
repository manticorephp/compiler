<?php
// An unhinted __toString returning an untyped property (Laravel's HtmlString): php declares it `: string`, so the value is converted on return.
class H {
    protected $html;
    public function __construct($html = '') { $this->html = $html; }
    public function toHtml() { return $this->html; }
    public function __toString() { return $this->toHtml() ?? ''; }
}
function make(int $k): mixed { return $k === 0 ? new H('a') : new H($k); }
echo make(0), "\n";
echo make(5), "\n";
echo new H(1.5), '|', new H(null), "|\n";
$s = (string)make(7);
var_dump($s);
var_dump((new ReflectionMethod('H', '__toString'))->getReturnType()?->getName());
