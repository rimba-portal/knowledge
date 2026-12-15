<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Http\UI\Staff\Resources\StaffCertificates\Pages;

use Filament\Resources\Pages\ListRecords;
use Rimba\Knowledge\Http\UI\Staff\Resources\StaffCertificates\StaffCertificateResource;

class ListStaffCertificates extends ListRecords
{
    protected static string $resource = StaffCertificateResource::class;
}
