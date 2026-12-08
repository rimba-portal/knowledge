<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Illuminate\Support\Facades\DB;
use Rimba\Knowledge\Enums\AttemptStatus;
use Rimba\Knowledge\Enums\LearningStatus;
use Rimba\Knowledge\Enums\QuestionBankStatus;
use Rimba\Knowledge\Models\QualificationAnswer;
use Rimba\Knowledge\Models\QualificationAttempt;
use Rimba\Knowledge\Models\QualificationTest;
use Rimba\People\Models\Staff;
use RuntimeException;

final class BuildQualificationAttempt
{
    public function handle(QualificationTest $test, Staff $staff): QualificationAttempt
    {
        $staffUuid = (string) ($staff->uuid ?? '');
        if ($staffUuid === '') {
            throw new RuntimeException('The Staff record must expose a UUID for MES synchronization.');
        }

        return DB::transaction(function () use ($test, $staff, $staffUuid): QualificationAttempt {
            $test = QualificationTest::query()->lockForUpdate()->findOrFail($test->getKey());
            if ($test->status !== LearningStatus::Active) {
                throw new RuntimeException('Only active qualification tests can be attempted.');
            }

            $attempts = $test->attempts()->where('staff_id', $staff->getKey());
            if ($test->attempt_limit !== null && (clone $attempts)->count() >= $test->attempt_limit) {
                throw new RuntimeException('The attempt limit has been reached.');
            }

            if ($test->minimum_score_for_retry !== null) {
                $minimum = (float) $test->minimum_score_for_retry;
                if ($minimum < 0 || $minimum > 100) {
                    throw new RuntimeException('The minimum retry score must be between 0 and 100.');
                }

                if ((clone $attempts)->where(fn ($query) => $query
                    ->where('status', '!=', AttemptStatus::Submitted->value)
                    ->orWhereNull('score')
                    ->orWhere('score', '<', $minimum))->exists()) {
                    throw new RuntimeException('The previous attempt must be submitted with at least the minimum retry score.');
                }
            }

            $qualificationAttempt = QualificationAttempt::query()->create([
                'qualification_test_id' => $test->getKey(),
                'staff_id' => $staff->getKey(),
                'staff_uuid' => $staffUuid,
                'status' => AttemptStatus::InProgress,
                'passing_score_snapshot' => $test->passing_score,
                'started_at' => now(),
            ]);

            $sequence = 0;
            $totalPoints = 0.0;
            foreach ($test->materials()->with('documentRevision')->orderBy('sequence')->get() as $material) {
                $bank = $material->documentRevision->questionBanks()
                    ->where('status', QuestionBankStatus::Active->value)
                    ->latest('reviewed_at')
                    ->first();
                if ($bank === null) {
                    throw new RuntimeException('Every test material must have an active question bank for its exact document revision.');
                }

                $limit = $material->question_limit ?? $test->question_limit;
                $questions = collect($bank->questions ?? [])
                    ->filter(fn (array $question): bool => (bool) $question['is_active'])
                    ->shuffle();
                if ($limit !== null) {
                    $questions = $questions->take($limit);
                }
                if ($questions->isEmpty()) {
                    throw new RuntimeException('An active question bank contains no selectable questions.');
                }

                foreach ($questions as $question) {
                    $sequence++;
                    $options = collect($question['options'])->values();
                    $correct = $options->filter(fn (array $option): bool => (bool) $option['is_correct'])
                        ->map(fn (array $option): string => (string) $option['id'])->values()->all();
                    if ($correct === []) {
                        throw new RuntimeException('Every selected question must have at least one correct option.');
                    }

                    QualificationAnswer::query()->create([
                        'qualification_attempt_id' => $qualificationAttempt->getKey(),
                        'question_uuid' => $question['id'],
                        'question_type' => $question['type'],
                        'question_text' => $question['prompt'],
                        'question_image' => $question['image'] ?? null,
                        'explanation' => $question['explanation'] ?? null,
                        'options_snapshot' => $options->map(fn (array $option, int $index): array => [
                            'id' => (string) $option['id'],
                            'answer' => $option['answer'],
                            'sequence' => $index,
                        ])->all(),
                        'correct_option_ids' => $correct,
                        'points' => $question['points'],
                        'sequence' => $sequence,
                    ]);
                    $totalPoints += (float) $question['points'];
                }
            }

            $qualificationAttempt->forceFill(['question_count' => $sequence, 'total_points' => $totalPoints])->save();

            return $qualificationAttempt->refresh()->load('answers');
        });
    }
}
