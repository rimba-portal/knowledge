<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use Rimba\Base\Support\JsonSeedThruModel;
use Rimba\Knowledge\Actions\IssueStaffCertification;
use Rimba\Knowledge\Models\CertificationScheme;
use Rimba\Knowledge\Services\CertificationRequirementEvaluator;
use RuntimeException;

final class JsonCatalogueSeedTest extends TestCase
{
    private Manager $manager;

    private mixed $previousResolver;

    private Container $previousContainer;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $container = new Container;
        $this->previousContainer = Container::getInstance();
        Container::setInstance($container);
        $container->instance('config', new Repository(['bites.model_scan_paths' => [__DIR__.'/../../src/Models']]));
        $this->manager = new Manager($container);
        $this->manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);

        $container->instance('db', $this->manager->getDatabaseManager());
        $container->instance('db.schema', $this->manager->getConnection()->getSchemaBuilder());
        $container->instance('files', new Filesystem);
        $container->instance('events', new Dispatcher($container));
        Facade::setFacadeApplication($container);
        $this->previousResolver = Model::getConnectionResolver();
        $this->manager->setAsGlobal();
        $this->manager->bootEloquent();

        foreach (['staff', 'org_teams', 'job_roles'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
        }
        Schema::create('org_units', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
        });
        foreach (['000401_create_knowledge_document_tables', '000402_create_knowledge_learning_tables',
            '000403_create_knowledge_qualification_tables', '000405_create_knowledge_certification_tables',
            '000406_embed_questions_in_question_banks', '000407_add_competency_catalogue_fields',
            '000408_create_competency_evidence_tables', '000409_create_authorization_and_history_tables',
            '000410_create_competency_tasks'] as $name) {
            $migration = require __DIR__.'/../../database/migrations/0002_01_01_'.$name.'.php';
            $migration->up();
        }
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'knowledge-seed-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*.json') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        if ($this->previousResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->previousResolver);
        }
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_supplied_catalogue_is_reseedable_and_preserves_natural_key_relations(): void
    {
        $this->manager->table('org_units')->insert(['id' => 1, 'code' => 'ATM']);
        foreach (glob(__DIR__.'/../../../../database/seeds/0*.json') as $file) {
            copy($file, $this->directory.DIRECTORY_SEPARATOR.basename($file));
        }

        (new JsonSeedThruModel($this->directory))->run();
        $tables = ['kn_document_types', 'kn_documents', 'kn_document_revisions', 'kn_question_banks',
            'kn_learning_modules', 'kn_module_documents', 'kn_courses', 'kn_course_modules',
            'kn_qualification_tests', 'kn_qualification_test_materials', 'kn_competency_evidence_definitions',
            'kn_certification_schemes', 'kn_certification_requirements'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = $this->manager->table($table)->count();
        }
        self::assertSame(7, $counts['kn_documents']);
        self::assertSame(7, $counts['kn_certification_requirements']);
        (new JsonSeedThruModel($this->directory))->run();
        foreach ($counts as $table => $count) {
            self::assertSame($count, $this->manager->table($table)->count(), $table);
        }

        $document = $this->manager->table('kn_documents')->where('code', 'PG-00154')->first();
        self::assertSame('22', $this->manager->table('kn_document_revisions')->where('id', $document->current_revision_id)->value('revision_code'));
        $module = $this->manager->table('kn_learning_modules')->where('code', 'GEN-ATM-IND-001')->first();
        $material = $this->manager->table('kn_module_documents')->where('learning_module_id', $module->id)->orderBy('sequence')->first();
        self::assertSame(10, $material->sequence);
        self::assertSame('acknowledge', $material->completion_rule);
        self::assertEquals(1, $material->is_required);
        $requirement = $this->manager->table('kn_certification_requirements')->where('code', 'OJT_20D')->first();
        self::assertSame($this->manager->table('kn_competency_evidence_definitions')->where('code', 'EV-DA-OJT-20D-001')->value('id'), $requirement->target_uuid);

        $scheme = CertificationScheme::query()->where('code', 'CERT-DA-OP-L2-NON-AUTO-001')->sole();
        try {
            (new IssueStaffCertification(new CertificationRequirementEvaluator))->handle($scheme, 1, scopeType: $scheme->scope_type, scopeUuid: $scheme->scope_uuid);
            self::fail('Unsupported evidence requirements must block issuance.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('Unknown required certification requirement type', $runtimeException->getMessage());
        }
        self::assertSame(0, $this->manager->table('kn_staff_certifications')->count());
    }

    public function test_missing_and_ambiguous_relations_roll_back_the_whole_file(): void
    {
        $file = $this->directory.DIRECTORY_SEPARATOR.'020_documents.json';
        file_put_contents($file, json_encode(['kn_documents' => [
            ['code' => 'GOOD', 'name' => 'Good', 'org_unit_@code' => 'ATM'],
            ['code' => 'BAD', 'name' => 'Bad', 'org_unit_@code' => 'MISSING'],
        ]]));
        $this->manager->table('org_units')->insert(['code' => 'ATM']);
        try {
            (new JsonSeedThruModel($this->directory))->run();
            self::fail('Missing relation must fail.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('020_documents.json', $runtimeException->getMessage());
            self::assertStringContainsString('row 2', $runtimeException->getMessage());
            self::assertStringContainsString('orgUnit', $runtimeException->getMessage());
            self::assertStringContainsString('MISSING', $runtimeException->getMessage());
        }
        self::assertSame(0, $this->manager->table('kn_documents')->count());

        $this->manager->table('org_units')->insert(['code' => 'ATM']);
        try {
            (new JsonSeedThruModel($this->directory))->run();
            self::fail('Ambiguous relation must fail.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('row 1', $runtimeException->getMessage());
            self::assertStringContainsString('ambiguous', $runtimeException->getMessage());
        }
        self::assertSame(0, $this->manager->table('kn_documents')->count());
    }
}
