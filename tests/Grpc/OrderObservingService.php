<?php

declare(strict_types=1);

namespace Sailantis\SymfonyVolucer\Tests\Grpc;

use Volucer\Grpc\Context;

/**
 * A handler that records how many resets had already run when it was entered.
 *
 * The ordering the bridge promises — reset first, then the call — is not observable from a return
 * value, so it is observed from inside the handler instead. `ResetterSpy::$shared` is how the
 * handler finds the spy the runner was given.
 */
final class OrderObservingService
{
    /** @var list<int> */
    public static array $observed = [];

    public function SayHello(Context $ctx, FakeMessage $in): FakeMessage
    {
        self::$observed[] = ResetterSpy::$shared?->resets ?? -1;

        return new FakeMessage('seen:' . $in->payload);
    }
}
