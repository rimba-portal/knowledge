<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Rimba\Knowledge\Events\WorkAuthorizationChanged;
use RuntimeException;

#[Table(name: 'kn_work_authorizations')]
class WorkAuthorization extends Model
{
    use HasUuids;

    private static bool $creatingFromAction = false;

    private bool $controlledTransition = false;

    protected static function booted(): void
    {
        static::creating(function (): void {
            if (! self::$creatingFromAction) {
                throw new RuntimeException('Work authorization must be created through the authorization action.');
            }
        });
        static::updating(function (WorkAuthorization $authorization): void {
            if (! $authorization->controlledTransition || $authorization->isDirty([
                'staff_id', 'staff_certification_id', 'scope_type', 'scope_uuid', 'effective_at',
                'expires_at', 'authorized_by', 'reason', 'authorization_snapshot',
            ])) {
                throw new RuntimeException('Authorization details and snapshots are immutable.');
            }
        });
        static::deleting(fn (): never => throw new RuntimeException('Work authorization history cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'effective_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'authorization_snapshot' => 'array',
        ];
    }

    public function certification(): BelongsTo
    {
        return $this->belongsTo(StaffCertification::class, 'staff_certification_id');
    }

    public function isActive(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->status === 'active'
            && $this->effective_at->lessThanOrEqualTo($at)
            && ($this->expires_at === null || $this->expires_at->greaterThan($at))
            && $this->certification()->firstOrFail()->isCurrent($at);
    }

    public static function activate(StaffCertification $certification, string $scopeType, string $scopeUuid, int $authorizerId, string $reason): self
    {
        return DB::transaction(function () use ($certification, $scopeType, $scopeUuid, $authorizerId, $reason): self {
            $certification = StaffCertification::query()->lockForUpdate()->findOrFail($certification->getKey());
            $policy = $certification->authorization_policy_snapshot;
            $minimum = $policy['independent_work_minimum_level'] ?? null;
            if (! $certification->isCurrent() || ! is_int($minimum) || $minimum < 2 || $minimum > 4
                || $certification->competency_level === null || $certification->competency_level < $minimum
                || $certification->scope_type !== $scopeType || $certification->scope_uuid !== $scopeUuid
                || trim($scopeType) === '' || ! Str::isUuid($scopeUuid) || trim($reason) === '') {
                throw new RuntimeException('A current, sufficiently qualified certificate and matching scope are required for work authorization.');
            }
            if ($certification->workAuthorizations()->where('status', 'active')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists()) {
                throw new RuntimeException('The certification already has an active work authorization.');
            }

            self::$creatingFromAction = true;
            try {
                $authorization = new self;
                $authorization->forceFill([
                    'staff_id' => $certification->staff_id,
                    'staff_certification_id' => $certification->getKey(),
                    'scope_type' => $scopeType,
                    'scope_uuid' => $scopeUuid,
                    'status' => 'active',
                    'effective_at' => now(),
                    'expires_at' => $certification->expires_at,
                    'authorized_by' => $authorizerId,
                    'reason' => $reason,
                    'authorization_snapshot' => [
                        'certification_id' => (string) $certification->getKey(),
                        'competency_level' => $certification->competency_level,
                        'policy' => $policy,
                        'scope_type' => $scopeType,
                        'scope_uuid' => $scopeUuid,
                    ],
                ])->save();
            } finally {
                self::$creatingFromAction = false;
            }
            WorkAuthorizationChanged::dispatch($authorization->eventPayload());

            return $authorization;
        });
    }

    public function suspend(): void
    {
        if ($this->getConnection()->transactionLevel() === 0) {
            throw new RuntimeException('Authorization changes require a transaction.');
        }
        $current = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
        $this->setRawAttributes($current->getAttributes(), true);
        if ($this->status !== 'active') {
            return;
        }
        $this->controlledTransition = true;
        try {
            $this->forceFill(['status' => 'suspended'])->save();
        } finally {
            $this->controlledTransition = false;
        }
        WorkAuthorizationChanged::dispatch($this->eventPayload());
    }

    /** @return array<string, mixed> */
    private function eventPayload(): array
    {
        return [
            'authorization_id' => (string) $this->getKey(),
            'staff_id' => $this->staff_id,
            'certification_id' => (string) $this->staff_certification_id,
            'scope_type' => $this->scope_type,
            'scope_uuid' => $this->scope_uuid,
            'status' => $this->status,
            'effective_at' => $this->effective_at->toAtomString(),
            'expires_at' => $this->expires_at?->toAtomString(),
        ];
    }
}
