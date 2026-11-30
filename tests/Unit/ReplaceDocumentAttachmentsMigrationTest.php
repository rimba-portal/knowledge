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
use Rimba\Knowledge\Actions\SubmitDocumentRevisionForApproval;
use Rimba\Knowledge\Contracts\DocumentRevisionApprovalGateway;
use Rimba\Knowledge\Enums\RevisionStatus;
use Rimba\Knowledge\Models\DocumentRevision;

final class ReplaceDocumentAttachmentsMigrationTest extends TestCase
{
    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    public function test_upgrade_discards_legacy_rows_and_rollback_recreates_empty_tables(): void
    {
        $container = new Container;
        $manager = new Manager($container);
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        $container->instance('db.schema', $manager->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);

        Schema::create('kn_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->softDeletes();
        });
        Schema::create('kn_document_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('document_id')->constrained('kn_documents');
        });
        Schema::create('kn_document_files', fn (Blueprint $table) => $table->uuid('id')->primary());
        Schema::create('kn_document_links', fn (Blueprint $table) => $table->uuid('id')->primary());
        $manager->getConnection()->table('kn_document_files')->insert(['id' => 'file']);
        $manager->getConnection()->table('kn_document_links')->insert(['id' => 'link']);

        $migration = require __DIR__.'/../../database/migrations/0002_01_01_000405_replace_document_attachments.php';
        $migration->up();

        self::assertTrue(Schema::hasColumns('kn_document_revisions', ['source_type', 'file_path', 'url']));
        self::assertFalse(Schema::hasTable('kn_document_files'));
        self::assertFalse(Schema::hasTable('kn_document_links'));

        $migration->down();

        self::assertFalse(Schema::hasColumn('kn_document_revisions', 'source_type'));
        self::assertSame(0, $manager->getConnection()->table('kn_document_files')->count());
        self::assertSame(0, $manager->getConnection()->table('kn_document_links')->count());
    }

    public function test_file_and_url_revisions_can_be_submitted(): void
    {
        $container = new Container;
        $manager = new Manager($container);
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        $container->instance('db', $manager->getDatabaseManager());
        $container->instance('db.schema', $manager->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        $previousResolver = Model::getConnectionResolver();
        $manager->setAsGlobal();
        $manager->bootEloquent();

        try {
            Schema::create('kn_documents', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->softDeletes();
            });
            Schema::create('kn_document_revisions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('document_id');
                $table->string('status');
                $table->string('source_type');
                $table->string('file_path')->nullable();
                $table->string('url')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->integer('approved_by')->nullable();
                $table->timestamps();
            });
            $manager->getConnection()->table('kn_documents')->insert(['id' => 'document']);

            $gateway = $this->createMock(DocumentRevisionApprovalGateway::class);
            $gateway->expects(self::exactly(2))->method('submit')->willReturn(null);
            $submitDocumentRevisionForApproval = new SubmitDocumentRevisionForApproval($gateway);

            foreach ([
                ['source_type' => 'file', 'file_path' => 'knowledge/documents/document.pdf'],
                ['source_type' => 'url', 'url' => 'https://example.com/doc'],
            ] as $content) {
                $revision = DocumentRevision::query()->create([
                    'document_id' => 'document',
                    'status' => RevisionStatus::Draft,
                    ...$content,
                ]);

                self::assertSame(RevisionStatus::PendingApproval, $submitDocumentRevisionForApproval->handle($revision)->status);
            }
        } finally {
            if ($previousResolver === null) {
                Model::unsetConnectionResolver();
            } else {
                Model::setConnectionResolver($previousResolver);
            }
        }
    }
}
