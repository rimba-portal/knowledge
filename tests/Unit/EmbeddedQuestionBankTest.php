<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use Rimba\Knowledge\Actions\BuildQualificationAttempt;
use Rimba\Knowledge\Actions\GradeQualificationAttempt;
use Rimba\Knowledge\Models\QualificationTest;
use Rimba\Knowledge\Models\QuestionBank;
use Rimba\Knowledge\Services\ScoreCalculator;
use Rimba\People\Models\Staff;
use RuntimeException;

final class EmbeddedQuestionBankTest extends TestCase
{
    private Manager $manager;

    private mixed $previousResolver;

    private Container $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $container = new Container;
        $this->manager = new Manager($container);
        $this->manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);

        $container->instance('db', $this->manager->getDatabaseManager());
        $container->instance('db.schema', $this->manager->getConnection()->getSchemaBuilder());
        $container->instance('events', new Dispatcher($container));
        Facade::setFacadeApplication($container);
        $this->previousResolver = Model::getConnectionResolver();
        $this->manager->setAsGlobal();
        $this->manager->bootEloquent();

        Schema::create('kn_document_revisions', fn (Blueprint $table) => $table->uuid('id')->primary());
        Schema::create('staff', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid');
        });
        Schema::create('org_units', fn (Blueprint $table) => $table->id());
        Schema::create('org_teams', fn (Blueprint $table) => $table->id());
        $migration = require __DIR__.'/../../database/migrations/0002_01_01_000403_create_knowledge_qualification_tables.php';
        $migration->up();
        Schema::table('kn_qualification_tests', fn (Blueprint $table) => $table->decimal('minimum_score_for_retry', 5, 2)->nullable());
        $this->previousContainer = Container::getInstance();
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        if ($this->previousResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->previousResolver);
        }
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_migration_preserves_question_ids_options_and_attempt_history(): void
    {
        $db = $this->manager->getConnection();
        $db->table('kn_document_revisions')->insert(['id' => 'revision']);
        $db->table('staff')->insert(['id' => 1, 'uuid' => 'staff-uuid']);
        $db->table('org_units')->insert(['id' => 1]);
        $db->table('kn_question_banks')->insert(['id' => 'bank', 'document_revision_id' => 'revision', 'name' => 'Bank']);
        $db->table('kn_questions')->insert([
            'id' => 'question', 'question_bank_id' => 'bank', 'type' => 'single_choice',
            'prompt' => 'Prompt', 'points' => 2, 'metadata' => '{"source":"legacy"}',
        ]);
        $db->table('kn_question_options')->insert([
            ['id' => 'correct', 'question_id' => 'question', 'answer' => 'Yes', 'is_correct' => true, 'sequence' => 1],
            ['id' => 'wrong', 'question_id' => 'question', 'answer' => 'No', 'is_correct' => false, 'sequence' => 0],
        ]);
        $db->table('kn_qualification_tests')->insert(['id' => 'test', 'code' => 'T', 'name' => 'Test', 'org_unit_id' => 1]);
        $db->table('kn_qualification_attempts')->insert([
            'id' => 'attempt', 'qualification_test_id' => 'test', 'staff_id' => 1,
            'staff_uuid' => 'staff-uuid', 'passing_score_snapshot' => 80,
        ]);
        $db->table('kn_qualification_answers')->insert([
            'id' => 'answer', 'qualification_attempt_id' => 'attempt', 'question_id' => 'question',
            'question_uuid' => 'question', 'question_type' => 'single_choice', 'question_text' => 'Frozen prompt',
            'options_snapshot' => '[{"id":"correct","answer":"Yes"}]', 'correct_option_ids' => '["correct"]', 'points' => 2,
        ]);

        $migration = require __DIR__.'/../../database/migrations/0002_01_01_000406_embed_questions_in_question_banks.php';
        $migration->up();

        self::assertFalse(Schema::hasTable('kn_questions'));
        self::assertFalse(Schema::hasTable('kn_question_options'));
        self::assertFalse(Schema::hasColumn('kn_qualification_answers', 'question_id'));
        $question = QuestionBank::query()->findOrFail('bank')->questions[0];
        self::assertSame('question', $question['id']);
        self::assertSame(['source' => 'legacy'], $question['metadata']);
        self::assertSame(['wrong', 'correct'], array_column($question['options'], 'id'));
        self::assertTrue($question['options'][1]['is_correct']);
        $answer = $db->table('kn_qualification_answers')->where('id', 'answer')->first();
        self::assertSame('question', $answer->question_uuid);
        self::assertSame('Frozen prompt', $answer->question_text);
        self::assertSame('["correct"]', $answer->correct_option_ids);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_attempt_snapshots_and_grades_embedded_questions(): void
    {
        $db = $this->manager->getConnection();
        $db->table('kn_document_revisions')->insert(['id' => 'revision']);
        $db->table('staff')->insert(['id' => 1, 'uuid' => 'staff-uuid']);
        $db->table('org_units')->insert(['id' => 1]);
        $migration = require __DIR__.'/../../database/migrations/0002_01_01_000406_embed_questions_in_question_banks.php';
        $migration->up();

        $questions = [
            [
                'id' => 'question', 'type' => 'single_choice', 'prompt' => 'Original', 'image' => 'pictures/example.webp',
                'explanation' => 'Explanation', 'points' => 2, 'is_active' => true,
                'options' => [
                    ['id' => 'correct', 'answer' => 'Yes', 'is_correct' => true],
                    ['id' => 'wrong', 'answer' => 'No', 'is_correct' => false],
                ],
            ],
            ['id' => 'inactive', 'is_active' => false],
        ];
        $bank = QuestionBank::query()->create([
            'document_revision_id' => 'revision', 'name' => 'Bank', 'status' => 'active', 'questions' => $questions,
        ]);
        $test = QualificationTest::query()->create([
            'code' => 'T', 'name' => 'Test', 'org_unit_id' => 1, 'status' => 'active',
            'passing_score' => 80, 'question_limit' => 1,
        ]);
        $test->materials()->create(['document_revision_id' => 'revision', 'sequence' => 0]);
        $staff = (new Staff)->forceFill(['id' => 1, 'uuid' => 'staff-uuid']);

        $attempt = (new BuildQualificationAttempt)->handle($test, $staff);
        self::assertSame(1, $attempt->question_count);
        $answer = $attempt->answers->first();
        self::assertSame('question', $answer->question_uuid);
        self::assertSame('pictures/example.webp', $answer->question_image);
        self::assertSame(['correct'], $answer->correct_option_ids);
        self::assertSame(['correct', 'wrong'], array_column($answer->options_snapshot, 'id'));
        self::assertArrayNotHasKey('is_correct', $answer->options_snapshot[0]);

        $questions[0]['prompt'] = 'Changed';
        $questions[0]['image'] = null;
        $bank->update(['questions' => $questions]);
        $graded = (new GradeQualificationAttempt(new ScoreCalculator))->handle($attempt, ['question' => 'correct']);
        self::assertTrue($graded->passed);
        self::assertSame('Original', $graded->answers->first()->question_text);
        self::assertSame('pictures/example.webp', $graded->answers->first()->question_image);

        $secondQuestion = $questions[0];
        $secondQuestion['id'] = 'second-question';
        $questions[] = $secondQuestion;
        $bank->update(['questions' => $questions]);
        $limitedAttempt = (new BuildQualificationAttempt)->handle($test, $staff);
        self::assertSame(1, $limitedAttempt->question_count);
        self::assertContains($limitedAttempt->answers->first()->question_uuid, ['question', 'second-question']);

        array_pop($questions);
        $questions[0]['options'][0]['is_correct'] = false;
        $bank->update(['questions' => $questions]);
        try {
            (new BuildQualificationAttempt)->handle($test, $staff);
            self::fail('Questions without a correct option must be rejected.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('at least one correct option', $runtimeException->getMessage());
        }
        self::assertSame(2, $test->attempts()->count());

        $questions[0]['is_active'] = false;
        $bank->update(['questions' => $questions]);
        try {
            (new BuildQualificationAttempt)->handle($test, $staff);
            self::fail('Banks without active questions must be rejected.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('no selectable questions', $runtimeException->getMessage());
        }
        self::assertSame(2, $test->attempts()->count());
    }

    public function test_configured_retry_requires_previous_submitted_score_and_respects_attempt_limit(): void
    {
        $db = $this->manager->getConnection();
        $db->table('kn_document_revisions')->insert(['id' => 'revision']);
        $db->table('org_units')->insert(['id' => 1]);
        $migration = require __DIR__.'/../../database/migrations/0002_01_01_000406_embed_questions_in_question_banks.php';
        $migration->up();
        QuestionBank::query()->create([
            'document_revision_id' => 'revision', 'name' => 'Bank', 'status' => 'active',
            'questions' => [[
                'id' => 'question', 'type' => 'single_choice', 'prompt' => 'Question',
                'points' => 1, 'is_active' => true,
                'options' => [
                    ['id' => 'yes', 'answer' => 'Yes', 'is_correct' => true],
                    ['id' => 'no', 'answer' => 'No', 'is_correct' => false],
                ],
            ]],
        ]);
        $test = QualificationTest::query()->create([
            'code' => 'T', 'name' => 'Test', 'org_unit_id' => 1, 'status' => 'active',
            'passing_score' => 100, 'attempt_limit' => 2, 'minimum_score_for_retry' => 85,
        ]);
        $test->materials()->create(['document_revision_id' => 'revision']);
        foreach ([84, 85, 99] as $score) {
            $staffId = $score;
            $db->table('staff')->insert(['id' => $staffId, 'uuid' => "staff-{$staffId}"]);
            $db->table('kn_qualification_attempts')->insert([
                'id' => "attempt-{$staffId}", 'qualification_test_id' => $test->id, 'staff_id' => $staffId,
                'staff_uuid' => "staff-{$staffId}", 'status' => 'submitted', 'score' => $score,
                'passing_score_snapshot' => 100,
            ]);
            $staff = (new Staff)->forceFill(['id' => $staffId, 'uuid' => "staff-{$staffId}"]);
            try {
                $attempt = (new BuildQualificationAttempt)->handle($test, $staff);
                self::assertGreaterThanOrEqual(85, $score);
                $graded = (new GradeQualificationAttempt(new ScoreCalculator))->handle($attempt, ['question' => 'no']);
                self::assertFalse($graded->passed);
                try {
                    (new BuildQualificationAttempt)->handle($test, $staff);
                    self::fail('A third attempt must be blocked.');
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString('attempt limit', $exception->getMessage());
                }
            } catch (RuntimeException $exception) {
                self::assertSame(84, $score);
                self::assertStringContainsString('minimum retry score', $exception->getMessage());
            }
        }
    }
}
