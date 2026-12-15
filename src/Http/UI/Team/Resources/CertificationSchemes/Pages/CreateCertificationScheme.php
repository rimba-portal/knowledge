<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes\Pages;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Artisan;
use Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes\CertificationSchemeResource;

class CreateCertificationScheme extends CreateRecord
{
    protected static string $resource = CertificationSchemeResource::class;

    protected function afterCreate(): void
    {
        Artisan::call('knowledge:sync-badge-certificates');
    }
}
