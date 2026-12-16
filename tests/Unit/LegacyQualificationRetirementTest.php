<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rimba\Knowledge\Services\MesProjectionService;

final class LegacyQualificationRetirementTest extends TestCase
{
    public function test_mes_service_no_longer_exposes_qualification_projection(): void
    {
        self::assertFalse(method_exists(MesProjectionService::class, 'qualificationTestResult'));
        self::assertTrue(method_exists(MesProjectionService::class, 'assessmentResult'));
    }
}
