<?php
// a property read of an object narrowed to a class nothing declares (`$r instanceof CliRequest && $r->command`) never runs
final class Request { public string $path = '/'; }
final class Stack { public function getCurrentRequest(): ?Request { return new Request(); } }
final class Listener {
    public function __construct(private Stack $requestStack) {}
    public function initialize(string $command): string {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request instanceof \Absent\Console\CliRequest || $request->command !== $command) {
            return 'skip ' . $request->path;
        }
        return 'cli ' . $request->command;
    }
}
echo (new Listener(new Stack()))->initialize('list'), "\n";
