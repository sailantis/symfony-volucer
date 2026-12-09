<?php

declare(strict_types=1);

namespace Sailantis\SymfonyVolucer\Tests;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A kernel the extension can be compiled against.
 *
 * The extension references `kernel` and the runner's first argument is typed to this interface, so
 * a stand-in that did not implement it would fail at service creation rather than at compile time
 * — which is the distinction the extension tests are about.
 */
final class SymfonyVolucerExtensionTestKernel implements HttpKernelInterface
{
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        return new Response('ok');
    }
}
