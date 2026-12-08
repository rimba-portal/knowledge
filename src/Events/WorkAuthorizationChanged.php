<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final class WorkAuthorizationChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param array<string, mixed> $payload */
    public function __construct(public readonly array $payload) {}
}
