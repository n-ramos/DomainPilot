<?php

namespace App\Policies;

use App\Models\Domain;
use App\Models\User;

/** La visibilité est assurée par Domain::visibleTo ; ici, le droit de modifier. */
class DomainPolicy
{
    public function update(User $user, Domain $domain): bool
    {
        if ($user->workspace()->id !== $domain->workspace_id) {
            return false;
        }

        return $user->isOwner() || ($domain->project_id && $user->projects()->wherePivot('role', 'editor')->whereKey($domain->project_id)->exists());
    }
}
