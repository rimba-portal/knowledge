<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Rimba\AssessmentMaker\Models\Assessment;
use Rimba\AssessmentMaker\Models\AssessmentAttempt;
use Rimba\Knowledge\Models\DocumentRevision;
use Rimba\Knowledge\Services\MesProjectionService;

#[Description('Print an IEC 62264/MESA projection for a Knowledge record.')]
#[Signature('knowledge:mes-payload {type : assessment|assessment-result|work-document-reference} {uuid} {--work-record=}')]
final class BuildMesPayloadCommand extends Command
{
    public function handle(MesProjectionService $projections): int
    {
        $payload = match ((string) $this->argument('type')) {
            'assessment' => $projections->assessmentSpecification(Assessment::query()->findOrFail($this->argument('uuid'))),
            'assessment-result' => $projections->assessmentResult(AssessmentAttempt::query()->findOrFail($this->argument('uuid'))),
            'work-document-reference' => $projections->workDocumentReference(
                (string) $this->option('work-record'),
                DocumentRevision::query()->findOrFail($this->argument('uuid')),
            ),
            default => null,
        };
        if ($payload === null || (($this->argument('type') === 'work-document-reference') && blank($this->option('work-record')))) {
            $this->components->error('Unsupported type or missing --work-record value.');

            return self::FAILURE;
        }
        $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
