<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use Rimba\Knowledge\Actions\ApplyDocumentRevisionDecision;
use Rimba\Knowledge\Actions\PublishDocumentRevision;
use Rimba\Knowledge\Enums\RevisionStatus;
use Rimba\Knowledge\Models\Document;
use Rimba\Knowledge\Models\DocumentRevision;
use Rimba\Knowledge\Models\ModuleDocument;
use Rimba\Knowledge\Support\SeedReferences;
use RuntimeException;

final class DocumentModuleApprovalLifecycleTest extends TestCase
{
    private ?Container $previousContainer = null;

    private mixed $previousResolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);
        $manager = new Manager($container);
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $container->instance('db', $manager->getDatabaseManager());
        $container->instance('db.schema', $manager->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        $this->previousResolver = Model::getConnectionResolver();
        $manager->setAsGlobal();
        $manager->bootEloquent();
        Model::clearBootedModels();

        Schema::create('kn_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->string('status')->default('draft');
            $table->uuid('current_revision_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('kn_document_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('document_id');
            $table->string('revision_code');
            $table->string('title');
            $table->string('status');
            $table->timestamp('approved_at')->nullable();
            $table->integer('approved_by')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->integer('published_by')->nullable();
            $table->timestamps();
        });
        Schema::create('kn_module_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('learning_module_id');
            $table->uuid('document_id');
            $table->integer('sequence')->default(0);
            $table->boolean('is_required')->default(true);
            $table->string('completion_rule')->default('view');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Model::clearBootedModels();
        if ($this->previousResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->previousResolver);
        }
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_approval_immediately_supersedes_previous_approved_and_effective_revisions(): void
    {
        $document = Document::create(['code' => 'DOC-001', 'name' => 'Safety', 'status' => 'active']);
        $old = DocumentRevision::create([
            'document_id' => $document->id, 'revision_code' => 'A',
            'title' => 'Old', 'status' => 'effective',
        ]);
        $document->update(['current_revision_id' => $old->id]);
        $moduleMaterial = ModuleDocument::create([
            'learning_module_id' => '2a43262c-7f01-4848-bca6-b0f844d41110',
            'document_id' => $document->id,
        ]);
        $next = DocumentRevision::create([
            'document_id' => $document->id, 'revision_code' => 'B',
            'title' => 'New', 'status' => 'pending_approval',
        ]);

        (new ApplyDocumentRevisionDecision)->approve($next, 8);
        self::assertSame(RevisionStatus::Superseded, $old->refresh()->status);
        self::assertSame(RevisionStatus::Approved, $next->refresh()->status);
        self::assertSame($next->id, $document->refresh()->current_revision_id);
        self::assertSame($document->id, $moduleMaterial->refresh()->document_id);
        self::assertSame($next->id, $moduleMaterial->fresh('document.currentRevision')->currentRevision()?->id);
        self::assertNotNull($next->approved_at);

        (new PublishDocumentRevision)->handle($next, 8);
        self::assertSame(RevisionStatus::Effective, $next->refresh()->status);
        self::assertSame(RevisionStatus::Superseded, $old->refresh()->status);
    }

    public function test_legacy_revision_seed_ref_now_attaches_document_without_changing_history(): void
    {
        $document = Document::create(['code' => 'DOC-SEED', 'name' => 'Seeded']);
        $revision = DocumentRevision::create([
            'document_id' => $document->id, 'revision_code' => 'A', 'title' => 'Initial',
            'status' => 'approved',
        ]);
        self::assertSame(['document_id' => $document->id],
            SeedReferences::documentRevision(['document_code' => 'DOC-SEED', 'revision_code' => 'A']));
        self::assertSame(['document_id' => $document->id],
            SeedReferences::document(['document_code' => 'DOC-SEED']));
        self::assertSame($revision->id, $revision->refresh()->id);
    }

    public function test_reject_keeps_current_revision_and_superseded_revision_cannot_be_republished(): void
    {
        $document = Document::create(['code' => 'DOC-002', 'name' => 'Policy']);
        $first = DocumentRevision::create([
            'document_id' => $document->id, 'revision_code' => '1', 'title' => 'First', 'status' => 'pending_approval',
        ]);
        (new ApplyDocumentRevisionDecision)->approve($first);
        $rejected = DocumentRevision::create([
            'document_id' => $document->id, 'revision_code' => '2', 'title' => 'Rejected', 'status' => 'pending_approval',
        ]);
        (new ApplyDocumentRevisionDecision)->reject($rejected);
        self::assertSame($first->id, $document->refresh()->currentRevision?->id);
        $second = DocumentRevision::create([
            'document_id' => $document->id, 'revision_code' => '3', 'title' => 'Third', 'status' => 'pending_approval',
        ]);
        (new ApplyDocumentRevisionDecision)->approve($second);
        self::assertSame(RevisionStatus::Superseded, $first->refresh()->status);
        $this->expectException(RuntimeException::class);
        (new PublishDocumentRevision)->handle($first);
    }
}
