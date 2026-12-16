<?php

declare(strict_types=1);
use Rimba\Knowledge\Models\CertificationRequirement;
use Rimba\Knowledge\Models\CertificationScheme;
use Rimba\Knowledge\Models\Course;
use Rimba\Knowledge\Models\Document;
use Rimba\Knowledge\Models\DocumentRevision;
use Rimba\Knowledge\Models\LearningModule;
use Rimba\Knowledge\Models\StaffCertification;
use Rimba\Organization\Models\OrgTeam;
use Rimba\Organization\Models\OrgUnit;
use Rimba\People\Models\Staff;

return [
    'knowledge' => [
        'models' => [
            'document' => Document::class,
            'document_revision' => DocumentRevision::class,
            'learning_module' => LearningModule::class,
            'course' => Course::class,
            'certification_scheme' => CertificationScheme::class,
            'certification_requirement' => CertificationRequirement::class,
            'staff_certification' => StaffCertification::class,
            'staff' => Staff::class,
            'org_unit' => OrgUnit::class,
            'org_team' => OrgTeam::class,
        ],
        // Enable only after historic qualification and question-bank evidence is archived.
        'retire_legacy_qualification_tables' => env('RIMBA_KNOWLEDGE_RETIRE_LEGACY_QUALIFICATIONS', false),
        'mes' => [
            'namespace_uuid' => env('RIMBA_KNOWLEDGE_MES_NAMESPACE', '2d54a2b7-8fb6-5a3a-a4e5-b9c67cf8a80b'),
        ],
    ],
];
