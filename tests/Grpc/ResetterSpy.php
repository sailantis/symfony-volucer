<?php

declare(strict_types=1);

namespace Sailantis\SymfonyVolucer\Tests\Grpc;

use Symfony\Contracts\Service\ResetInterface;

/**
 * A reset service, so a test can assert the resetter ran.
 *
 * `ResetInterface` is the contract `kernel.reset` uses, so implementing it rather than a bare
 * class keeps the spy substitutable for the real `services_resetter`.
 */
final class ResetterSpy implements ResetInterface
{
    /** The spy a handler can look at, for asserting the order the bridge runs things in. */
    public static ?self $shared = null;

    public int $resets = 0;

    public function reset(): void
    {
        $this->resets++;
    }
}
