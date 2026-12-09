<?php

declare(strict_types=1);

namespace Sailantis\SymfonyVolucer\Grpc;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Volucer\Grpc\ServiceDispatcher;

/**
 * The SDK's dispatcher, wired to the Symfony container.
 *
 * The dispatcher itself is framework-agnostic: it knows how to strip a gRPC frame and how to turn
 * a thrown exception into a status code, but not how to build a handler or where to report an
 * unexpected failure. This wires those two seams to Symfony — handlers are fetched from the
 * service container like any other service, and failures go to the `logger` service.
 */
final class GrpcDispatcher
{
    /** The service id Symfony registers Monolog under, honoured first because it is public. */
    public const LOGGER = 'logger';

    /**
     * The ids a logger may be reachable through, in the order they are tried.
     *
     * `logger` first: FrameworkBundle makes it public, so `has()` answers true on a compiled
     * container. The PSR-3 id is what a modern application autowires and what a hand-built
     * container in a test will have, and a compiled container makes it private — `has()` then
     * answers false, which is why the public id is tried first.
     */
    private const LOGGER_IDS = [
        self::LOGGER,
        LoggerInterface::class,
    ];

    /**
     * Build a dispatcher with the given services registered.
     *
     * Handlers are resolved **once**, at registration, so a handler is an ordinary long-lived
     * service. A service that is `shared: false` is rebuilt on every `get()`, which means a call
     * sees a fresh one — the same rule the container already applies everywhere else.
     *
     * Resolution is container-first, then class name. A compiled application container knows every
     * service id, so the first branch is the normal one; a bare `Container` — a test, or an
     * application that never registered the handler — would otherwise refuse a perfectly good
     * handler class, and a worker that cannot start is worse than one that builds the class itself.
     *
     * A project with no services registered gets a dispatcher with nothing in it, and every call
     * is `UNIMPLEMENTED` — the truthful answer for an application that serves no gRPC, and the
     * reason a worker that serves both HTTP and calls needs no configuration.
     *
     * @param array<string, class-string> $services gRPC service name => handler service id
     */
    public static function create(ContainerInterface $container, array $services = []): ServiceDispatcher
    {
        $dispatcher = new ServiceDispatcher(
            static function (string $class) use ($container): object {
                $handler = $container->has($class) ? $container->get($class) : new $class();

                if (!is_object($handler)) {
                    throw new \RuntimeException(sprintf(
                        'the container returned %s for %s; a gRPC handler must be an object',
                        get_debug_type($handler),
                        $class,
                    ));
                }

                return $handler;
            },
            self::reporter($container),
        );

        foreach ($services as $name => $handler) {
            $dispatcher->service($name, $handler);
        }

        return $dispatcher;
    }

    /**
     * The logger seam, or null to fall back to the SDK's `error_log()`.
     *
     * A gRPC client reads only a status code, so an unexpected failure needs a second channel to
     * be diagnosable at all. `logger` is a private service in a compiled container and may be
     * absent in a bare one, and a missing logger must not be fatal on the path that *reports* an
     * error — hence the `null` fallback to the SDK's own `error_log()`.
     */
    private static function reporter(ContainerInterface $container): ?\Closure
    {
        foreach (self::LOGGER_IDS as $id) {
            if (!$container->has($id)) {
                continue;
            }

            $logger = $container->get($id);

            if (!$logger instanceof LoggerInterface) {
                continue;
            }

            return static function (string $message, \Throwable $error) use ($logger): void {
                $logger->error($message, ['exception' => $error]);
            };
        }

        return null;
    }
}
