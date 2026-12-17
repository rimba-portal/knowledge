<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Policies;

use App\Models\User;
use Rimba\Knowledge\Models\LearningModule;
use Rimba\Knowledge\Services\KnowledgeAccessibility;

final readonly class LearningModulePolicy
{
    public function __construct(private KnowledgeAccessibility $knowledgeAccessibility) {}

    public function before(User $user): ?bool
    {
        return true; // $user->can('knowledge.manage') ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return true; // $user->can('knowledge.view');
    }

    public function view(User $user, LearningModule $module): bool
    {
        return true; // $user->can('knowledge.view')
        // && $user->staff !== null
        // && $this->knowledgeAccessibility->allows($user->staff, $module);
    }
}
