<?php

declare(strict_types=1);

namespace Sailantis\SymfonyVolucer\Grpc;

use Volucer\Grpc\ServiceDispatcher;
use Volucer\GrpcResponse;
use Volucer\Request as VolucerRequest;
use Volucer\Response as VolucerResponse;
use Volucer\Worker;

/**
 * The gRPC half of a worker.
 *
 * Volucer serves both protocols from one process: a call is identified by its content type, so
 * registering a handler here is all it takes for a worker that already serves pages to answer
 * calls too. The SDK owns the wire format and the dispatch — unframing, parsing, framing, and
 * mapping an exception to a status — and this class adds the two things only a Symfony bridge can:
 *
 * - **the reset**, on the same boundary the framework uses;
 * - **a last-resort net**, so one broken call cannot cost the worker the calls queued behind it.
 *
 * ## Why the reset runs *before* a call
 *
 * `Kernel::handle()` does not reset `services_resetter` when a request ends. It sets a flag, and
 * the resetter actually runs at the start of the next request, inside `boot()` — Symfony's own
 * answer to "one unit of work at a time on one container". A call never goes through `handle()`,
 * so the bridge has to place the reset itself, and placing it *before* the call is what keeps a
 * mixed worker correct: a page that left a `kernel.reset`-able service holding request state is
 * cleaned before the call reads it, exactly as the page after it would have been.
 *
 * What a call leaves behind is then cleaned by the next unit of work, whichever protocol it is —
 * the framework's own rule rather than a second one.
 */
final class GrpcWorker
{
    /**
     * @param \Closure(): void|null $reset Runs before every call. The runner passes the container's
     *        own `services_resetter`.
     */
    public function __construct(
        private readonly ServiceDispatcher $dispatcher,
        private readonly ?\Closure $reset = null,
    ) {
    }

    /**
     * Register the gRPC handler on a worker.
     *
     * Separate from {@see run()} so a worker can serve both protocols: the HTTP loop owns
     * `run()`, and this only decides who answers a call.
     */
    public function register(Worker $worker): void
    {
        $worker->onGrpc($this->handler($worker));
    }

    /**
     * Serve gRPC calls *only*, with no HTTP routes.
     *
     * For a process that exists to answer calls. A worker that serves both calls {@see register()}
     * and then runs its HTTP loop instead.
     */
    public function run(?Worker $worker = null): void
    {
        $worker ??= Worker::connect();

        $this->register($worker);

        $worker->run(static fn (VolucerRequest $request): VolucerResponse => new VolucerResponse(
            404,
            [['Content-Type', 'text/plain; charset=utf-8']],
            "this worker serves gRPC calls; an HTTP request reached it because its backend has no\n"
            . 'HTTP route and this process has no HTTP handler' . "\n",
        ));
    }

    /**
     * Answer one call.
     *
     * The superglobals are cleared after the call rather than before it, because they are process
     * state a SAPI would have discarded with the process — the same clear, in the same place, that
     * the HTTP half does in its `finally`.
     */
    public function answer(VolucerRequest $request): GrpcResponse
    {
        if ($this->reset !== null) {
            ($this->reset)();
        }

        try {
            return $this->dispatcher->handle($request);
        } finally {
            self::clearSuperglobals();
        }
    }

    /**
     * The closure the SDK calls.
     *
     * The last-resort net is here rather than in {@see answer()} for the same reason it is in the
     * HTTP loop: the dispatcher turns application failures into statuses, so reaching the `catch`
     * means the *bridge* failed, and one broken call must not cost the worker every call behind it.
     *
     * @return \Closure(VolucerRequest, Worker): GrpcResponse
     */
    private function handler(Worker $worker): \Closure
    {
        return function (VolucerRequest $request) use ($worker): GrpcResponse {
            try {
                return $this->answer($request);
            } catch (\Throwable $error) {
                $worker->emitLog(
                    'unhandled gRPC error: ' . $error::class . ': ' . $error->getMessage(),
                    'error',
                );

                return GrpcResponse::fail(
                    GrpcResponse::INTERNAL,
                    'the application failed to answer this call',
                );
            }
        };
    }

    private static function clearSuperglobals(): void
    {
        $_SERVER = [];
        $_COOKIE = [];
        $_GET = [];
        $_POST = [];
        $_FILES = [];
        $_REQUEST = [];
    }
}
