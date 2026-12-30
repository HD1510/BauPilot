<?php

namespace App\Jobs;

use App\Models\Company;
use App\Support\Inbox\InboxSync;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * KI-Sortierung nach „Jetzt abrufen": läuft im Hintergrund, damit die
 * Seite sofort antwortet. Der Mandantenkontext kommt explizit über die
 * company_id in der Payload (Abschnitt 3), nie aus einer Session.
 */
class SortInboxMessages implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    // Mehrfaches Klicken stellt den Auftrag nicht mehrfach ein.
    public int $uniqueFor = 300;

    public function __construct(public int $companyId) {}

    public function uniqueId(): string
    {
        return (string) $this->companyId;
    }

    public function handle(CompanyContext $context, InboxSync $sync): void
    {
        $company = Company::query()->find($this->companyId);

        if ($company === null) {
            return;
        }

        $context->runFor($company, fn (): int => $sync->categorizePending());
    }
}
