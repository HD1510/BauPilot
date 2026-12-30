<?php

namespace App\Http\Controllers\Inbox;

use App\Enums\MailCategory;
use App\Http\Controllers\Controller;
use App\Jobs\SortInboxMessages;
use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Models\Project;
use App\Models\Supplier;
use App\Support\Inbox\InboxSync;
use App\Support\Inbox\MailboxException;
use App\Support\Inbox\PartnerAssigner;
use App\Support\Inbox\PartnerMatch;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Posteingang der Startseite: abrufen, abhaken, Kategorie korrigieren.
 */
class InboxController extends Controller
{
    public function sync(CompanyContext $context, InboxSync $sync): RedirectResponse
    {
        Gate::authorize('update', InboxMessage::class);

        $mailbox = Mailbox::query()->first();

        if ($mailbox === null) {
            return back()->with('error', 'Es ist noch kein Postfach verbunden.');
        }

        try {
            $new = $sync->fetch($mailbox);
        } catch (MailboxException $e) {
            return back()->with('error', $e->getMessage());
        }

        // Die KI sortiert im Hintergrund nach – die Seite antwortet sofort.
        if ($sync->pendingCount() > 0) {
            SortInboxMessages::dispatch($context->requireId());
        }

        return back()->with('success', match ($new) {
            0 => 'Keine neuen E-Mails.',
            1 => '1 neue E-Mail abgerufen.',
            default => "{$new} neue E-Mails abgerufen.",
        });
    }

    public function update(Request $request, InboxMessage $message, PartnerAssigner $assigner): RedirectResponse
    {
        Gate::authorize('update', InboxMessage::class);

        $validated = $request->validate([
            'done' => ['sometimes', 'boolean'],
            'category' => ['sometimes', Rule::enum(MailCategory::class)],
            // „customer:12" / „supplier:5" oder null zum Lösen.
            'partner' => ['sometimes', 'nullable', 'string', 'regex:/^(customer|supplier):\d+$/'],
            'project' => ['sometimes', 'nullable', 'integer'],
        ], [], ['category' => 'Kategorie', 'partner' => 'Zuordnung', 'project' => 'Projekt']);

        if (array_key_exists('done', $validated)) {
            $done = (bool) $validated['done'];

            $message->done_at = $done ? Date::now() : null;
            $message->done_by = $done ? $request->user()?->id : null;
        }

        if (array_key_exists('category', $validated)) {
            // Von Hand korrigiert: die KI fasst die Nachricht nicht mehr an.
            $message->category = MailCategory::from($validated['category']);
            $message->sorted_by = InboxMessage::SORTED_BY_USER;
            $message->body = null;
        }

        $message->save();

        if (array_key_exists('project', $validated)) {
            return $this->updateProject($message, $validated['project'], $assigner);
        }

        if (! array_key_exists('partner', $validated)) {
            return back();
        }

        if ($validated['partner'] === null) {
            $assigner->clear($message);

            return back()->with('success', 'Zuordnung gelöst.');
        }

        [$kind, $id] = explode(':', $validated['partner']);

        // Über den Mandanten-Scope: Partner fremder Firmen gibt es hier nicht.
        $partner = $kind === PartnerMatch::KIND_CUSTOMER
            ? Customer::query()->find((int) $id)
            : Supplier::query()->find((int) $id);

        if ($partner === null) {
            return back()->withErrors(['partner' => 'Diesen Kunden bzw. Lieferanten gibt es nicht (mehr).']);
        }

        $others = $assigner->assign($message, $partner);

        return back()->with('success', "Zugeordnet zu {$partner->name}.".match (true) {
            $message->from_email === null => '',
            $others === 0 => ' Künftige E-Mails dieses Absenders werden automatisch zugeordnet.',
            $others === 1 => ' 1 weitere E-Mail dieses Absenders wurde mit zugeordnet.',
            default => " {$others} weitere E-Mails dieses Absenders wurden mit zugeordnet.",
        });
    }

    private function updateProject(InboxMessage $message, ?int $projectId, PartnerAssigner $assigner): RedirectResponse
    {
        if ($projectId === null) {
            $assigner->clearProject($message);

            return back()->with('success', 'Projekt-Zuordnung gelöst.');
        }

        // Über den Mandanten-Scope: Projekte fremder Firmen gibt es hier nicht.
        $project = Project::query()->find($projectId);

        if ($project === null) {
            return back()->withErrors(['project' => 'Dieses Projekt gibt es nicht (mehr).']);
        }

        $others = $assigner->assignProject($message, $project);

        return back()->with('success', "Dem Projekt „{$project->title}“ zugeordnet.".match (true) {
            $others === 0 => '',
            $others === 1 => ' 1 weitere E-Mail aus demselben Verlauf wurde mit zugeordnet.',
            default => " {$others} weitere E-Mails aus demselben Verlauf wurden mit zugeordnet.",
        });
    }

    public function doneAll(Request $request): RedirectResponse
    {
        Gate::authorize('update', InboxMessage::class);

        $validated = $request->validate([
            'category' => ['nullable', Rule::enum(MailCategory::class)],
        ], [], ['category' => 'Kategorie']);

        $count = InboxMessage::query()
            ->whereNull('done_at')
            ->when($validated['category'] ?? null, fn ($query, $category) => $query->where('category', $category))
            ->update(['done_at' => Date::now(), 'done_by' => $request->user()?->id]);

        return back()->with('success', $count === 1 ? '1 E-Mail als erledigt markiert.' : "{$count} E-Mails als erledigt markiert.");
    }
}
