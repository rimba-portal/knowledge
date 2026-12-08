<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Models\StaffCertification;

final class ExpireStaffCertification
{
    public function handle(StaffCertification $certification, int $actorId): StaffCertification
    {
        return $certification->transition(CertificationStatus::Expired, $actorId, 'validity_expired');
    }
}
