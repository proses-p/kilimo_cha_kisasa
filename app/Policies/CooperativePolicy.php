<?php

namespace App\Policies;

use App\Models\Cooperative;
use App\Models\User;

class CooperativePolicy
{
    public function manageOfficials(User $user, Cooperative $cooperative): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        if ((int) $cooperative->submitted_by === (int) $user->id) {
            return true;
        }

        return $cooperative->officials()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->exists();
    }

    public function registerDocument(User $user, Cooperative $cooperative): bool
    {
        return $this->manageOfficials($user, $cooperative)
            || (int) $cooperative->submitted_by === (int) $user->id;
    }

    public function manageRules(User $user, Cooperative $cooperative): bool
    {
        return $this->manageOfficials($user, $cooperative);
    }
}
