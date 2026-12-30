<?php

namespace App\Policies;

use App\Enums\CompanyRole;
use App\Models\User;

/**
 * Die E-Mails des Firmenpostfachs sehen und abhaken nur admin und büro –
 * die Rolle Baustelle bekommt sie nie zu Gesicht.
 */
class InboxMessagePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->office($user);
    }

    public function update(User $user): bool
    {
        return $this->office($user);
    }

    private function office(User $user): bool
    {
        return in_array($user->currentRole(), [CompanyRole::Admin, CompanyRole::Office], true);
    }
}
