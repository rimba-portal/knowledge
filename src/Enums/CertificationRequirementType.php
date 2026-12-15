<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Enums;

enum CertificationRequirementType: string
{
    case AssessmentBadge = 'assessment_badge';
    // Retained only to read historical requirement snapshots; not eligible for new certificates.
    case CourseCompletion = 'course_completion';
    case QualificationTest = 'qualification_test';
}
