<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\TestCase;
use Rimba\Knowledge\Actions\SubmitDocumentRevisionForApproval;
use Rimba\Knowledge\Contracts\DocumentRevisionApprovalGateway;
use Rimba\Knowledge\Enums\RevisionStatus;
use Rimba\Knowledge\Models\DocumentRevision;
use RuntimeException;

final class DocumentRevisionContentTest extends TestCase
{
    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    public function test_content_requires_the_path_matching_its_type(): void
    {
        $documentRevision = new DocumentRevision(['source_type' => 'file', 'url' => 'https://example.com/doc']);
        self::assertFalse($documentRevision->hasContent());

        $documentRevision->file_path = 'knowledge/documents/document.pdf';
        self::assertTrue($documentRevision->hasContent());

        $documentRevision->source_type = 'url';
        self::assertTrue($documentRevision->hasContent());
        self::assertSame('https://example.com/doc', $documentRevision->contentUrl());

        $documentRevision->url = 'HTTPS://example.com/doc';
        self::assertTrue($documentRevision->hasContent());

        $documentRevision->url = 'javascript:alert(1)';
        self::assertFalse($documentRevision->hasContent());
        self::assertNull($documentRevision->contentUrl());

        $documentRevision->url = 'ftp://example.com/doc';
        self::assertFalse($documentRevision->hasContent());
    }

    public function test_uploaded_file_uses_a_temporary_local_disk_url(): void
    {
        Facade::setFacadeApplication(new Container);
        $disk = new class
        {
            public ?string $path = null;

            public function temporaryUrl(string $path, mixed $expiration): string
            {
                $this->path = $path;

                return 'https://example.com/temporary';
            }
        };
        $filesystem = new class($disk)
        {
            public ?string $diskName = null;

            public function __construct(private readonly object $disk) {}

            public function disk(string $name): object
            {
                $this->diskName = $name;

                return $this->disk;
            }
        };
        Storage::swap($filesystem);

        $documentRevision = new DocumentRevision(['source_type' => 'file', 'file_path' => 'knowledge/documents/document.pdf']);
        self::assertSame('https://example.com/temporary', $documentRevision->contentUrl());
        self::assertSame('local', $filesystem->diskName);
        self::assertSame('knowledge/documents/document.pdf', $disk->path);
    }

    public function test_submission_rejects_missing_or_invalid_content(): void
    {
        $gateway = $this->createMock(DocumentRevisionApprovalGateway::class);
        $gateway->expects(self::never())->method('submit');
        $documentRevision = new DocumentRevision(['status' => RevisionStatus::Draft, 'source_type' => 'url', 'url' => 'not a URL']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('file or a valid HTTP(S) URL');
        (new SubmitDocumentRevisionForApproval($gateway))->handle($documentRevision);
    }
}
