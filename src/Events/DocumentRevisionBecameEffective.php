<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Rimba\Knowledge\Models\DocumentRevision;

final readonly class DocumentRevisionBecameEffective
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(public DocumentRevision $revision) {}
}
