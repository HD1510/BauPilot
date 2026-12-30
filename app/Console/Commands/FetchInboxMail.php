<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Mailbox;
use App\Support\Inbox\InboxSync;
use App\Support\Inbox\MailboxException;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Console\Command;
use Throwable;

/**
 * Morgendlicher Abruf der Firmenpostfächer (05:30 Europe/Vienna): neue
 * E-Mails holen und gleich sortieren, damit die Startseite beim ersten
 * Blick fertig ist. Der Mandantenkontext wird je Firma explizit gesetzt.
 */
class FetchInboxMail extends Command
{
    protected $signature = 'baupilot:fetch-mail';

    protected $description = 'Ruft neue E-Mails der verbundenen Firmenpostfächer ab und sortiert sie';

    public function handle(CompanyContext $context, InboxSync $sync): int
    {
        $companies = Company::query()->whereNull('archived_at')->get();

        foreach ($companies as $company) {
            $context->runFor($company, function () use ($company, $sync): void {
                $mailbox = Mailbox::query()->first();

                if ($mailbox === null) {
                    return;
                }

                try {
                    $new = $sync->fetch($mailbox);
                    $sorted = $sync->categorizePending();

                    $this->info("{$company->name}: {$new} neu, {$sorted} von der KI sortiert");
                } catch (MailboxException $e) {
                    // Steht als Hinweis am Postfach und damit auf der Startseite.
                    $this->warn("{$company->name}: {$e->getMessage()}");
                } catch (Throwable $e) {
                    report($e);
                    $this->error("{$company->name}: Abruf fehlgeschlagen");
                }
            });
        }

        return self::SUCCESS;
    }
}
