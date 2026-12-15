<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Rimba\Knowledge\Models\QualificationAttempt;
use Rimba\Knowledge\Models\QualificationTest;
use Rimba\People\Models\Staff;
use RuntimeException;

/** Legacy qualification authoring is disabled; historical records remain readable. */
final class BuildQualificationAttempt
{
    public function handle(QualificationTest $test, Staff $staff): QualificationAttempt
    {
        throw new RuntimeException('Use rimba/assessment-maker for assessments.');
    }
}
