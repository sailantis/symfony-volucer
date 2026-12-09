<?php

declare(strict_types=1);

namespace Sailantis\SymfonyVolucer\Tests;

use PHPUnit\Framework\TestCase;
use Sailantis\SymfonyVolucer\DependencyInjection\Configuration;
use Sailantis\SymfonyVolucer\DependencyInjection\SymfonyVolucerExtension;
use Sailantis\SymfonyVolucer\WorkerRunner;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Volucer\Grpc\ServiceDispatcher;

/**
 * The extension, compiled.
 *
 * The gRPC dispatcher is a factory service and the resetter is an optional reference, and both are
 * things that only fail when the container is actually built — a test that only read the
 * definitions would pass and a deployment would not boot.
 */
final class SymfonyVolucerExtensionTest extends TestCase
{
    /**
     * A container with the two services the extension references but does not define.
     */
    private static function container(array $config = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        // Both are provided by FrameworkBundle in a real application; here they are stubs so the
        // extension can be compiled without one.
        $container->setDefinition('kernel', (new Definition(\stdClass::class))->setSynthetic(true));
        $container->set('kernel', new \stdClass());

        $extension = new SymfonyVolucerExtension();
        $extension->load([$config], $container);

        return $container;
    }

    public function test_it_registers_the_runner_and_the_dispatcher(): void
    {
        $container = self::container();

        self::assertTrue($container->hasDefinition(Configuration::RUNNER));
        self::assertTrue($container->hasDefinition(Configuration::DISPATCHER));

        // The dispatcher reads `grpc-services.php` from the project dir when it is built, which is
        // why it is a factory rather than an inline `new`.
        $dispatcher = $container->getDefinition(Configuration::DISPATCHER);
        self::assertSame([\Sailantis\SymfonyVolucer\Grpc\ServiceRegistry::class, 'load'], $dispatcher->getFactory());
        self::assertSame('%kernel.project_dir%', $dispatcher->getArgument(1));
    }

    public function test_the_runner_takes_the_dispatcher_and_an_optional_resetter(): void
    {
        $container = self::container();

        $arguments = $container->getDefinition(Configuration::RUNNER)->getArguments();

        self::assertInstanceOf(Reference::class, $arguments[3]);
        self::assertSame(Configuration::DISPATCHER, (string) $arguments[3]);

        self::assertInstanceOf(Reference::class, $arguments[4]);
        self::assertSame(
            ContainerBuilder::NULL_ON_INVALID_REFERENCE,
            $arguments[4]->getInvalidBehavior(),
            'a container with no services_resetter still builds',
        );
    }

    public function test_the_container_compiles_without_a_services_resetter(): void
    {
        // The property the optional reference exists for: an application whose container has no
        // resetter — a test kernel, or one that excludes FrameworkBundle's pass — still builds.
        $container = self::container();
        $container->compile();

        self::assertTrue($container->has(Configuration::RUNNER));
    }

    public function test_an_application_with_no_registration_file_still_gets_a_dispatcher(): void
    {
        // The dispatcher is built lazily, so the file is only read when the worker starts. A
        // project without one is not an error: the dispatcher is simply empty.
        $container = self::container();
        $container->getDefinition(Configuration::DISPATCHER)->setPublic(true);
        $container->compile();

        $dispatcher = $container->get(Configuration::DISPATCHER);

        self::assertInstanceOf(ServiceDispatcher::class, $dispatcher);
        self::assertSame([], $dispatcher->services());
    }

    public function test_a_registration_file_is_read_into_the_dispatcher_the_runner_gets(): void
    {
        // The whole path a deployment takes: a file in the project root, read by the factory, and
        // the resulting dispatcher reaching the runner as a shared service. A test that only read
        // the definition would not prove the file is read at all.
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'symfony-volucer-ext-' . bin2hex(random_bytes(6));
        mkdir($root, 0777, true);

        try {
            file_put_contents(
                $root . DIRECTORY_SEPARATOR . \Sailantis\SymfonyVolucer\Grpc\ServiceRegistry::FILE,
                "<?php\n\nuse Volucer\\Grpc\\ServiceDispatcher;\nuse Sailantis\\SymfonyVolucer\\Tests\\Grpc\\EchoService;\n\n"
                . "return static function (ServiceDispatcher \$rpc): void {\n"
                . "    \$rpc->service('greeter.Greeter', EchoService::class);\n};\n",
            );

            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $root);
            $container->setDefinition(
                'kernel',
                new Definition(\Sailantis\SymfonyVolucer\Tests\SymfonyVolucerExtensionTestKernel::class),
            );

            (new SymfonyVolucerExtension())->load([], $container);
            $container->compile();

            $dispatcher = $container->get(Configuration::DISPATCHER);
            self::assertSame(['greeter.Greeter'], $dispatcher->services());

            // And it is the *same* dispatcher the runner holds, so a service registered here is
            // one the worker will answer.
            $runner = $container->get(Configuration::RUNNER);
            $held = (new \ReflectionProperty($runner, 'grpcDispatcher'))->getValue($runner);
            self::assertSame($dispatcher, $held);
        } finally {
            @unlink($root . DIRECTORY_SEPARATOR . \Sailantis\SymfonyVolucer\Grpc\ServiceRegistry::FILE);
            @rmdir($root);
        }
    }

    public function test_disabling_the_extension_registers_nothing(): void
    {
        $container = self::container(['enabled' => false]);

        self::assertFalse($container->hasDefinition(Configuration::RUNNER));
        self::assertFalse($container->hasDefinition(Configuration::DISPATCHER));
    }

    public function test_the_runner_service_is_public(): void
    {
        // The front controller fetches it by id from the compiled container, so a private
        // definition would make `serve()` fail on a real deployment.
        $container = self::container();

        self::assertTrue($container->getDefinition(Configuration::RUNNER)->isPublic());
        self::assertTrue($container->getDefinition(Configuration::DISPATCHER)->isPublic());
    }

    public function test_the_runner_definition_names_the_runner_class(): void
    {
        $container = self::container();

        self::assertSame(
            WorkerRunner::class,
            $container->getDefinition(Configuration::RUNNER)->getClass(),
        );
    }
}
