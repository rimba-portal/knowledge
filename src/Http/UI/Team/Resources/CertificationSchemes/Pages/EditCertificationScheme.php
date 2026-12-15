<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes\Pages;

use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Artisan;
use Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes\CertificationSchemeResource;

class EditCertificationScheme extends EditRecord
{
    protected static string $resource = CertificationSchemeResource::class;

    protected function afterSave(): void
    {
        Artisan::call('knowledge:sync-badge-certificates');
    }
}
