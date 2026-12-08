<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Rimba\Knowledge\Models\QualificationAttempt;

final readonly class QualificationAttemptCompleted
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(public QualificationAttempt $attempt) {}
}
