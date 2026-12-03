<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Enums;

enum CertificationStatus: string
{
    case Pending = 'pending';
    case Certified = 'certified';
    case Suspended = 'suspended';
    case Decertified = 'decertified';
    case Expired = 'expired';
    case Withdrawn = 'withdrawn';
}
