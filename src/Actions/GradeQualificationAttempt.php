<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Rimba\Knowledge\Models\QualificationAttempt;
use Rimba\Knowledge\Services\ScoreCalculator;
use RuntimeException;

/** Legacy knowledge grading is disabled; badges are issued by assessment-maker only. */
final readonly class GradeQualificationAttempt
{
    public function __construct(private ScoreCalculator $scoreCalculator) {}

    /** @param array<string,mixed> $responses */
    public function handle(QualificationAttempt $attempt, array $responses): QualificationAttempt
    {
        throw new RuntimeException('Use rimba/assessment-maker for assessments.');
    }
}
