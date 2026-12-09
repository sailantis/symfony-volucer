<?php

declare(strict_types=1);

namespace Sailantis\SymfonyVolucer\DependencyInjection;

use Sailantis\SymfonyVolucer\Grpc\ServiceRegistry;
use Sailantis\SymfonyVolucer\WorkerRunner;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;
use Volucer\Grpc\ServiceDispatcher;

/**
 * Register the worker runner from the kernel.
 *
 * The kernel itself is injected by reference rather than fetched from the container as
 * `kernel`, because a bundle that looked its own host up by id would work in a full-stack
 * application and fail in a test container — and the thing this class registers is *the*
 * kernel's own runner.
 */
final class SymfonyVolucerExtension extends Extension
{
    /**
     * @param array<array<string, mixed>> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);

        if ($config['enabled'] !== true) {
            return;
        }

        // The gRPC dispatcher is a factory service: it reads `grpc-services.php` from the project
        // root when the container builds it, which is after the kernel has booted and its own
        // services are known. `%kernel.project_dir%` is the root an application puts that file in.
        $dispatcher = new Definition(ServiceDispatcher::class);
        $dispatcher->setFactory([ServiceRegistry::class, 'load']);
        $dispatcher->setArguments([
            new Reference('service_container'),
            '%kernel.project_dir%',
        ]);
        $dispatcher->setPublic(true);

        $container->setDefinition(Configuration::DISPATCHER, $dispatcher);

        $runner = new Definition(WorkerRunner::class);
        $runner->setPublic(true);
        $runner->setArguments([
            new Reference('kernel'),
            Configuration::trustedProxies($config),
            null,
            new Reference(Configuration::DISPATCHER),
            // Named, so a container without `services_resetter` — a test container, say — still
            // builds: a null is passed and the runner resets only the superglobals.
            new Reference('services_resetter', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);

        $container->setDefinition(Configuration::RUNNER, $runner);
    }

    public function getAlias(): string
    {
        return 'symfony_volucer';
    }
}
