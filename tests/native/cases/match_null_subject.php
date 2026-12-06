<?php
final class U {
    public function __construct(private ?string $host) {}
    public function win(string $path): string {
        $host = $this->host;
        return match (null) {
            $host => str_replace('/', '\\', $path),
            default => '\\\\' . $host . '\\' . str_replace('/', '\\', $path),
        };
    }
}
echo (new U(null))->win('a/b'), "\n", (new U('srv'))->win('a/b'), "\n";
