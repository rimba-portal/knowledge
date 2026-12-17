<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Services;

use Illuminate\Support\Collection;
use Rimba\AssessmentMaker\Models\Assessment;
use Rimba\AssessmentMaker\Models\AssessmentAttempt;
use Rimba\Knowledge\Models\DocumentRevision;
use Rimba\Knowledge\Support\StableUuid;

final class MesProjectionService
{
    /** @return array<string, mixed> */
    public function assessmentSpecification(Assessment $assessment): array
    {
        return [
            'uuid' => (string) $assessment->getKey(),
            'assessment_code' => $assessment->code,
            'badge_id' => $assessment->badge_id,
            'passing_score' => (float) $assessment->passing_mark,
            'learning_module_uuid' => $assessment->learning_module_id,
        ];
    }

    /** @return array<string, mixed> */
    public function assessmentResult(AssessmentAttempt $attempt): array
    {
        return [
            'uuid' => (string) $attempt->getKey(),
            'assessment_uuid' => (string) $attempt->assessment_id,
            'staff_id' => $attempt->staff_id,
            'score' => $attempt->score === null ? null : (float) $attempt->score,
            'passed' => (bool) $attempt->result,
            'submitted_at' => $attempt->created_at?->toAtomString(),
        ];
    }

    /** @param Collection<int, AssessmentAttempt> $attempts @return array<string, mixed> */
    public function personnelCapability(string $staffUuid, Collection $attempts): array
    {
        $namespace = (string) config('bites.knowledge.mes.namespace_uuid');

        return [
            'uuid' => StableUuid::v5($namespace, 'personnel-capability:'.$staffUuid),
            'staff_uuid' => $staffUuid,
            'skills_verified_json' => $attempts
                ->filter(fn (AssessmentAttempt $attempt): bool => $attempt->result === true)
                ->map(fn (AssessmentAttempt $attempt): array => [
                    'assessment_code' => $attempt->assessment?->code,
                    'badge_id' => $attempt->badge_id,
                    'assessment_uuid' => (string) $attempt->assessment_id,
                    'result_id' => (string) $attempt->getKey(),
                    'passed' => true,
                    'assessed_at' => $attempt->created_at?->toAtomString(),
                ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function workDocumentReference(string $workRecordUuid, DocumentRevision $revision): array
    {
        $namespace = (string) config('bites.knowledge.mes.namespace_uuid');
        $documentUuid = (string) $revision->document_id;
        $name = implode(':', [$workRecordUuid, $documentUuid, $revision->revision_code]);

        return [
            'uuid' => StableUuid::v5($namespace, 'work-document-reference:'.$name),
            'work_record_uuid' => $workRecordUuid,
            'dms_document_uuid' => $documentUuid,
            'revision_code' => $revision->revision_code,
        ];
    }
}
