<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ModuleDocumentMigrationTest extends TestCase
{
    private Manager $db;

    private Container $originalContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalContainer = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);
        $this->db = new Manager($container);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $container->instance('db', $this->db->getDatabaseManager());
        $container->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        Schema::create('kn_documents', fn (Blueprint $t) => $t->uuid('id')->primary());
        Schema::create('kn_document_revisions', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('document_id')->constrained('kn_documents');
        });
        Schema::create('kn_learning_modules', fn (Blueprint $t) => $t->uuid('id')->primary());
        Schema::create('kn_module_documents', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('learning_module_id')->constrained('kn_learning_modules');
            $t->foreignUuid('document_revision_id')->constrained('kn_document_revisions')->cascadeOnDelete();
            $t->unsignedInteger('sequence')->default(0);
            $t->boolean('is_required')->default(true);
            $t->string('completion_rule')->default('view');
            $t->timestamps();
            $t->unique(['learning_module_id', 'document_revision_id'], 'kn_module_documents_unique');
        });
        $this->db->table('kn_documents')->insert(['id' => 'aaa00000-0000-4000-8000-000000000001']);
        $this->db->table('kn_document_revisions')->insert([
            ['id' => 'bbb00000-0000-4000-8000-000000000001', 'document_id' => 'aaa00000-0000-4000-8000-000000000001'],
            ['id' => 'bbb00000-0000-4000-8000-000000000002', 'document_id' => 'aaa00000-0000-4000-8000-000000000001'],
        ]);
        $this->db->table('kn_learning_modules')->insert(['id' => 'ccc00000-0000-4000-8000-000000000001']);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance($this->originalContainer);
        parent::tearDown();
    }

    public function test_existing_revision_link_is_mapped_to_document_with_an_audit_snapshot(): void
    {
        $this->db->table('kn_module_documents')->insert([
            'id' => 'ddd00000-0000-4000-8000-000000000001',
            'learning_module_id' => 'ccc00000-0000-4000-8000-000000000001',
            'document_revision_id' => 'bbb00000-0000-4000-8000-000000000001',
        ]);
        $migration = require __DIR__.'/../../database/migrations/2026_12_16_000002_point_module_materials_to_documents.php';
        $migration->up();
        self::assertSame('aaa00000-0000-4000-8000-000000000001',
            $this->db->table('kn_module_documents')->value('document_id'));
        self::assertSame('bbb00000-0000-4000-8000-000000000001',
            $this->db->table('kn_module_document_revision_history')->value('document_revision_id'));
        self::assertFalse(Schema::hasColumn('kn_module_documents', 'document_revision_id'));
    }

    public function test_ambiguous_duplicate_document_links_abort_before_changing_schema(): void
    {
        $this->db->table('kn_module_documents')->insert([
            ['id' => 'ddd00000-0000-4000-8000-000000000001',
                'learning_module_id' => 'ccc00000-0000-4000-8000-000000000001',
                'document_revision_id' => 'bbb00000-0000-4000-8000-000000000001'],
            ['id' => 'ddd00000-0000-4000-8000-000000000002',
                'learning_module_id' => 'ccc00000-0000-4000-8000-000000000001',
                'document_revision_id' => 'bbb00000-0000-4000-8000-000000000002'],
        ]);
        $migration = require __DIR__.'/../../database/migrations/2026_12_16_000002_point_module_materials_to_documents.php';
        try {
            $migration->up();
            self::fail('Ambiguous module document revision links must block migration.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('multiple revisions', $exception->getMessage());
        }
        self::assertTrue(Schema::hasColumn('kn_module_documents', 'document_revision_id'));
        self::assertFalse(Schema::hasTable('kn_module_document_revision_history'));
    }
}
