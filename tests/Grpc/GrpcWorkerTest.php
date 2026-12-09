<?php

declare(strict_types=1);

namespace Sailantis\SymfonyVolucer\Tests\Grpc;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sailantis\SymfonyVolucer\Grpc\GrpcDispatcher;
use Sailantis\SymfonyVolucer\Tests\TestKernel;
use Sailantis\SymfonyVolucer\WorkerRunner;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Volucer\Frame;
use Volucer\GrpcResponse;
use Volucer\Header;
use Volucer\MessageType;
use Volucer\Worker;

/**
 * gRPC through the real worker loop.
 *
 * The SDK's own suite tests the framing and the dispatch. What is specific to this bridge is that
 * a call travels through the same loop as a page request and leaves the same kernel state behind —
 * both properties of the bytes on the wire, so both are asserted against real frames.
 */
final class GrpcWorkerTest extends TestCase
{
    /**
     * A runner serving pages with a closure kernel and calls with the given services.
     *
     * The container is Symfony's own `Container` rather than a stand-in: `get()` is what resolves
     * a handler, and the property under test is what the container does with a class name.
     *
     * @param array<string, class-string> $services
     */
    private static function runner(
        array $services,
        ?callable $kernel = null,
        ?Container $container = null,
    ): WorkerRunner {
        $container ??= new Container();

        return new WorkerRunner(
            new TestKernel($kernel ?? static fn (): Response => new Response('', 200)),
            grpcDispatcher: GrpcDispatcher::create($container, $services),
        );
    }

    /** Frame one message, as a gRPC client does. */
    private static function message(string $payload): string
    {
        return "\x00" . pack('N', strlen($payload)) . $payload;
    }

    /**
     * The metadata a call arrives with.
     *
     * @return array<string, mixed>
     */
    private static function callMetadata(string $uri): array
    {
        return [
            'method' => 'POST',
            'uri' => $uri,
            'protocol' => 'HTTP/2',
            'headers' => [
                ['content-type', 'application/grpc+proto'],
                ['te', 'trailers'],
                ['x-tenant', 'acme'],
            ],
            'remote_addr' => '127.0.0.1',
            'script_filename' => '/srv/app/public/index.php',
            'https' => false,
        ];
    }

    /**
     * Drive one wire exchange through the runner and decode every RESPONSE.
     *
     * @param list<array{metadata: array<string, mixed>, body?: string}> $calls
     * @return list<array{status: int, headers: array<string, string>, body: string}>
     */
    private static function drive(WorkerRunner $runner, array $calls): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');

        $wire = (new Frame(MessageType::HELLO, 0, json_encode(
            ['protocol_version' => Header::PROTOCOL_VERSION],
            JSON_THROW_ON_ERROR,
        ), Header::FLAG_LAST))->encode();

        foreach ($calls as $call) {
            $body = $call['body'] ?? '';

            $wire .= (new Frame(MessageType::REQUEST, 1, json_encode(
                $call['metadata'] + ['body_len' => strlen($body)],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            ), Header::FLAG_LAST))->encode();

            if ($body !== '') {
                $wire .= (new Frame(MessageType::BODY, 1, $body, Header::FLAG_LAST))->encode();
            }
        }

        fwrite($in, $wire);
        rewind($in);

        $runner->run(new Worker($in, $out, fopen('php://memory', 'w+')));

        rewind($out);
        $raw = (string) stream_get_contents($out);

        $answers = [];
        $offset = 0;

        while ($offset + Header::HEADER_LEN <= strlen($raw)) {
            $header = Header::decode(substr($raw, $offset, Header::HEADER_LEN));
            $offset += Header::HEADER_LEN;
            $payload = substr($raw, $offset, $header->payloadLen);
            $offset += $header->payloadLen;

            if ($header->messageType === MessageType::RESPONSE) {
                /** @var array{status: int, headers: list<array{0: string, 1: string}>} $head */
                $head = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

                $headers = [];
                foreach ($head['headers'] as [$name, $value]) {
                    $headers[strtolower($name)] = $value;
                }

                $answers[] = ['status' => $head['status'], 'headers' => $headers, 'body' => ''];
            } elseif ($header->messageType === MessageType::BODY) {
                $answers[count($answers) - 1]['body'] .= $payload;
            }
        }

        return $answers;
    }

    public function test_a_call_is_answered_with_a_framed_reply(): void
    {
        $runner = self::runner(['greeter.Greeter' => EchoService::class]);

        $answers = self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/SayHello'),
            'body' => self::message('ada'),
        ]]);

        self::assertCount(1, $answers);
        self::assertSame(200, $answers[0]['status'], 'a gRPC reply is an HTTP 200 whatever the outcome');
        self::assertSame('0', $answers[0]['headers']['grpc-status'] ?? null);
        self::assertSame('application/grpc+proto', $answers[0]['headers']['content-type'] ?? null);
        self::assertArrayNotHasKey('grpc-message', $answers[0]['headers'], 'a success has nothing to say');

        $reply = new FakeMessage();
        $reply->mergeFromString(substr($answers[0]['body'], 5));

        self::assertSame('hello:ada', $reply->payload);
    }

    public function test_a_call_to_an_unregistered_method_is_unimplemented(): void
    {
        $runner = self::runner(['greeter.Greeter' => EchoService::class]);

        $answers = self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/Nope'),
        ]]);

        self::assertSame(200, $answers[0]['status']);
        self::assertSame(
            (string) GrpcResponse::UNIMPLEMENTED,
            $answers[0]['headers']['grpc-status'] ?? null,
        );
        self::assertStringContainsString('Nope', $answers[0]['headers']['grpc-message'] ?? '');
        self::assertSame('', $answers[0]['body']);
    }

    public function test_an_exception_becomes_internal_and_is_not_leaked_to_the_client(): void
    {
        // The `logger` service is what makes the failure diagnosable at all: a client reads only a
        // status, so without a second channel the exception would vanish.
        $container = new Container();
        $container->set(GrpcDispatcher::LOGGER, new NullLogger());

        $runner = self::runner(['greeter.Greeter' => FailingService::class], container: $container);

        $answers = self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/Boom'),
        ]]);

        self::assertSame((string) GrpcResponse::INTERNAL, $answers[0]['headers']['grpc-status'] ?? null);
        self::assertStringNotContainsString(
            'kaboom',
            $answers[0]['headers']['grpc-message'] ?? '',
            'an exception message is as likely to hold a connection string as an explanation',
        );
    }

    public function test_an_http_request_still_reaches_the_kernel(): void
    {
        // The same loop serves both protocols, so a page request must not be intercepted by the
        // gRPC handler — that is what makes one worker serve both.
        $runner = self::runner(
            ['greeter.Greeter' => EchoService::class],
            static fn (Request $request): Response => new JsonResponse(['path' => $request->getPathInfo()]),
        );

        $answers = self::drive($runner, [[
            'metadata' => [
                'method' => 'GET',
                'uri' => '/nope',
                'protocol' => 'HTTP/1.1',
                'headers' => [['Host', 'example.test']],
                'remote_addr' => '127.0.0.1',
                'script_filename' => '/srv/app/public/index.php',
                'https' => false,
            ],
        ]]);

        self::assertSame(200, $answers[0]['status']);
        self::assertArrayNotHasKey('grpc-status', $answers[0]['headers']);
        self::assertSame(
            ['path' => '/nope'],
            json_decode($answers[0]['body'], true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function test_a_call_runs_the_container_resetter_and_clears_the_superglobals(): void
    {
        // A call never goes through `Kernel::handle()`, which is what arranges Symfony's
        // per-request reset. The runner has to put the reset on the same boundary `handle()` uses
        // — before the unit of work — and clear the superglobals after it.
        $resetter = new ResetterSpy();
        $runner = new WorkerRunner(
            new TestKernel(static fn (): Response => new Response('', 200)),
            grpcDispatcher: GrpcDispatcher::create(new Container(), ['greeter.Greeter' => EchoService::class]),
            resetter: $resetter,
        );

        $_COOKIE = ['leaked' => '1'];

        self::drive($runner, [
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('one')],
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('two')],
        ]);

        self::assertSame(2, $resetter->resets, 'the resetter ran once before each call');
        self::assertSame([], $_SERVER);
        self::assertSame([], $_COOKIE, 'what the call left behind is cleared, as after a page');
    }

    public function test_the_resetter_runs_before_the_handler_not_after(): void
    {
        // The order is the point of reusing `handle()`'s boundary: a service a *previous* unit of
        // work left holding state must be clean by the time the call reads it.
        $resetter = new ResetterSpy();
        ResetterSpy::$shared = $resetter;

        $runner = new WorkerRunner(
            new TestKernel(static fn (): Response => new Response('', 200)),
            grpcDispatcher: GrpcDispatcher::create(
                new Container(),
                ['greeter.Greeter' => OrderObservingService::class],
            ),
            resetter: $resetter,
        );

        self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/SayHello'),
            'body' => self::message('one'),
        ]]);

        self::assertSame(
            [1],
            OrderObservingService::$observed,
            'the handler ran with exactly one reset already behind it',
        );
    }

    public function test_a_handler_is_resolved_once_and_not_per_call(): void
    {
        $container = new Container();
        $handler = new EchoService();
        $container->set(EchoService::class, $handler);

        $runner = self::runner(['greeter.Greeter' => EchoService::class], container: $container);

        self::drive($runner, [
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('one')],
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('two')],
        ]);

        self::assertSame(['one', 'two'], $handler->seen, 'both calls reached the same instance');
    }
}
