<?php

declare(strict_types=1);

namespace Sailantis\SymfonyVolucer\Grpc;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Volucer\Grpc\ServiceDispatcher;

/**
 * Loads the application's gRPC service registrations.
 *
 * The loading itself is the SDK's — {@see \Volucer\Grpc\ServiceRegistry} reads `grpc-services.php`
 * from the project root — because it needs no container: a dispatcher already carries the resolver
 * that builds handlers. What is specific to Symfony is the dispatcher, whose resolver fetches
 * handlers from the service container and whose failures go to `logger`.
 *
 * The file sits in the project root and returns a callable receiving the {@see ServiceDispatcher}:
 *
 *     <?php
 *     use Volucer\Grpc\ServiceDispatcher;
 *
 *     return static function (ServiceDispatcher $rpc): void {
 *         $rpc->service('greeter.v1.Greeter', GreeterService::class);
 *     };
 *
 * A file rather than bundle configuration, because a handler is a service id and a compiled
 * container's ids are not known until it is built — this file is required when the worker starts,
 * after `boot()`, so it always sees a finished container.
 *
 * `ServiceRegistry` rather than `Services` because that is what it produces: a dispatcher with
 * services registered on it, ready to answer calls.
 */
final class ServiceRegistry
{
    /** The file an application puts its registrations in, relative to the project root. */
    public const FILE = \Volucer\Grpc\ServiceRegistry::FILE;

    /**
     * Build a dispatcher with the project's services registered.
     *
     * A project with no registration file gets a dispatcher with nothing in it: every call is then
     * `UNIMPLEMENTED`, which is the truthful answer for an application that has no gRPC services,
     * and it means a worker serving both protocols does not need the file to exist.
     */
    public static function load(ContainerInterface $container, string $projectRoot): ServiceDispatcher
    {
        return \Volucer\Grpc\ServiceRegistry::load(GrpcDispatcher::create($container), $projectRoot);
    }
}
