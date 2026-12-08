<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Models\StaffCertification;

final class DecertifyStaffCertification
{
    public function handle(StaffCertification $certification, int $actorId, string $reasonCode, ?string $notes = null): StaffCertification
    {
        return $certification->transition(CertificationStatus::Decertified, $actorId, $reasonCode, $notes);
    }
}
