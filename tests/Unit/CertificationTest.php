<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rimba\Knowledge\Enums\CertificationRequirementType;

final class CertificationTest extends TestCase
{
    public function test_only_assessment_badge_is_the_active_certification_requirement(): void
    {
        self::assertSame('assessment_badge', CertificationRequirementType::AssessmentBadge->value);
    }
}
