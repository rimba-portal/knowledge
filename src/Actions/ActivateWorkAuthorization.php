<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Rimba\Knowledge\Models\StaffCertification;
use Rimba\Knowledge\Models\WorkAuthorization;

final class ActivateWorkAuthorization
{
    public function handle(StaffCertification $certification, string $scopeType, string $scopeUuid, int $authorizerId, string $reason): WorkAuthorization
    {
        return WorkAuthorization::activate($certification, $scopeType, $scopeUuid, $authorizerId, $reason);
    }
}
