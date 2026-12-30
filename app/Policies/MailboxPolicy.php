<?php

namespace App\Policies;

use App\Enums\CompanyRole;
use App\Models\User;

/**
 * Das Firmenpostfach verbindet und trennt nur die Rolle admin.
 */
class MailboxPolicy
{
    public function manage(User $user): bool
    {
        return $user->currentRole() === CompanyRole::Admin;
    }
}
