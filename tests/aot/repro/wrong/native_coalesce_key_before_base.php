<?php
// Native backend: `$this->a[f()] ?? d` evaluates the base before the key, so a key call that replaces the array reads the old one.
// issue: #779
// @native
class H {
    public array $a = ['k' => 'old'];
    public function key(): string { $this->a = ['k' => 'new']; return 'k'; }
    public function via(): string { return $this->a[$this->key()] ?? 'miss'; }
}
echo (new H())->via(), "\n";
