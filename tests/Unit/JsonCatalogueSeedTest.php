<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rimba\Knowledge\Support\SeedReferences;

final class JsonCatalogueSeedTest extends TestCase
{
    public function test_legacy_qualification_is_not_a_supported_seed_target(): void
    {
        $this->expectException(\RuntimeException::class);
        SeedReferences::target(['kind' => 'qualification_test', 'code' => 'OBSOLETE']);
    }
}
