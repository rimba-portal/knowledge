<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rimba\AssessmentMaker\Models\Assessment;
use Rimba\Knowledge\Models\LearningModule;

final class AssessmentMakerIntegrationTest extends TestCase
{
    public function test_learning_modules_expose_assessments_relationship(): void
    {
        self::assertTrue(method_exists(LearningModule::class, 'assessments'));
        self::assertTrue(method_exists(Assessment::class, 'learningModule'));
    }
}
