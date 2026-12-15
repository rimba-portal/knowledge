<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Rimba\Knowledge\Http\UI\Team\Resources\CertificationSchemes\CertificationSchemeResource;

class ListCertificationSchemes extends ListRecords
{
    protected static string $resource = CertificationSchemeResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
