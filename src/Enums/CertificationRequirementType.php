<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Enums;

enum CertificationRequirementType: string
{
    case CourseCompletion = 'course_completion';
    case QualificationTest = 'qualification_test';
}
