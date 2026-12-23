<?php

use App\Kernel;
use Http\Request;
use Http\Response;
use Http\Server;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

// `composer: true` in manticore.json compiles the vendor/ packages into the binary; nothing is loaded from disk at run time.
require_once dirname(__DIR__).'/vendor/autoload.php';

// A compiled binary does not run the Symfony Runtime component that normally loads .env, so load it here.
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

// Build and compile the service container once, before the server starts: outside any request fiber, and shared by every forked worker.
$appEnv = getenv('APP_ENV') ?: 'prod';
$kernel = new Kernel(environment: $appEnv, debug: $appEnv === 'dev');
$kernel->boot();

// The kernel and its services are built for one request at a time (php-fpm's model): one request at a
// time through the kernel in a worker, concurrency from WORKERS.
$gate = new Async\Mutex();

(new Server('tcp://127.0.0.1:' . (getenv('PORT') ?: '8181')))
    ->workers((int)(getenv('WORKERS') ?: Server::CORES))   // >0 binds once, then forks that many workers under a supervisor; default: one per core
    ->maxRequests((int)(getenv('MAX_REQUESTS') !== false ? getenv('MAX_REQUESTS') : 100000))   // retire a worker after that many requests (0 = never); the supervisor starts a fresh one
    ->maxConnections(512)                      // per worker; the permit is taken BEFORE accept
    ->compat(true)
    ->onError(function (\Throwable $e, Request $req): Response {
        fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString() . "\n");
        return (new Response(500))->text("Internal Server Error\n");
    })
    ->serve(function (Request $req) use ($kernel, $gate): Response {
        return $gate->withLock(function () use ($kernel): Response {
            $request = SymfonyRequest::createFromGlobals();
            $kernelResponse = $kernel->handle($request);
            $kernel->terminate($request, $kernelResponse);

            $response = new Response($kernelResponse->getStatusCode(), $kernelResponse->getContent());
            foreach ($kernelResponse->headers->all() as $name => $values) {
                foreach ($values as $value) {
                    $response->addHeader($name, $value);
                }
            }
            return $response;
        });
    });
