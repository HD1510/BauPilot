<?php

namespace App\Http\Controllers;

use App\Enums\CompanyRole;
use App\Enums\MailCategory;
use App\Enums\ProjectStatus;
use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Inbox\InboxSync;
use App\Support\Inbox\PartnerMatch;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Startseite für Büro und Admin: der Überblick am Morgen. Erste
 * Funktion ist der sortierte Posteingang des Firmenpostfachs.
 */
class StartController extends Controller
{
    // Erledigte bleiben so lange über „Erledigte anzeigen" sichtbar.
    private const DONE_VISIBLE_DAYS = 7;

    private const MAX_ROWS = 300;

    private const SORTING_HINT_MINUTES = 10;

    /**
     * Auswahl für „Zuordnen": Projekte (laufende zuerst), Kunden, Lieferanten.
     *
     * @return list<array{key: string, kind: string, name: string, detail?: string|null, customer_id?: int}>
     */
    private function partnerOptions(): array
    {
        $options = [];

        $projects = Project::query()
            ->with(['customer' => fn ($query) => $query->withTrashed()->select(['id', 'name'])])
            ->orderByRaw('CASE WHEN status = ? THEN 1 ELSE 0 END', [ProjectStatus::Done->value])
            ->orderBy('title')
            ->get(['id', 'title', 'customer_id', 'status']);

        foreach ($projects as $project) {
            $options[] = [
                'key' => 'project:'.$project->id,
                'kind' => 'project',
                'name' => $project->title,
                'detail' => trim(($project->customer->name ?? '').($project->status === ProjectStatus::Done ? ' · abgeschlossen' : '')),
                'customer_id' => $project->customer_id,
            ];
        }

        foreach (Customer::query()->orderBy('name')->get(['id', 'name']) as $customer) {
            $options[] = ['key' => PartnerMatch::KIND_CUSTOMER.':'.$customer->id, 'kind' => PartnerMatch::KIND_CUSTOMER, 'name' => $customer->name];
        }

        foreach (Supplier::query()->where('active', true)->orderBy('name')->get(['id', 'name']) as $supplier) {
            $options[] = ['key' => PartnerMatch::KIND_SUPPLIER.':'.$supplier->id, 'kind' => PartnerMatch::KIND_SUPPLIER, 'name' => $supplier->name];
        }

        return $options;
    }

    public function __invoke(Request $request, CompanyContext $context, InboxSync $sync): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $role = $context->current() === null ? null : $user->currentRole();

        // Ohne Firma und für die Baustelle („Mein Tag") bleibt das
        // Dashboard die Einstiegsseite.
        if ($role === null || $role === CompanyRole::Site) {
            return redirect()->route('dashboard');
        }

        $mailbox = Mailbox::query()->first();
        $showDone = $request->boolean('erledigt');
        $doneSince = Date::now()->subDays(self::DONE_VISIBLE_DAYS);

        $messages = InboxMessage::query()
            ->with(['customer:id,name', 'supplier:id,name', 'project:id,title'])
            ->where(function ($query) use ($showDone, $doneSince): void {
                $query->whereNull('done_at');

                if ($showDone) {
                    $query->orWhere('done_at', '>=', $doneSince);
                }
            })
            ->orderByDesc('received_at')
            ->limit(self::MAX_ROWS)
            ->get();

        // „Wird noch sortiert" nur kurz nach dem Abruf anzeigen – läuft der
        // Hintergrunddienst nicht, soll die Seite nicht endlos nachladen.
        $sortingSince = $sync->pendingCount() > 0 ? Date::now()->subMinutes(self::SORTING_HINT_MINUTES) : null;

        return Inertia::render('start', [
            'today' => Date::now('Europe/Vienna')->toDateString(),
            'mailbox' => $mailbox === null ? null : [
                'address' => $mailbox->readAddress(),
                'last_synced_at' => $mailbox->last_synced_at?->toIso8601String(),
                'last_error' => $mailbox->last_error,
            ],
            'canManageMailbox' => $user->can('manage', Mailbox::class),
            'categories' => array_map(fn (MailCategory $category): array => [
                'value' => $category->value,
                'label' => $category->label(),
            ], MailCategory::cases()),
            'messages' => $messages->map(fn (InboxMessage $message): array => [
                'id' => $message->id,
                'from_name' => $message->from_name,
                'from_email' => $message->from_email,
                'subject' => $message->subject,
                'summary' => $message->summary,
                'preview' => $message->preview,
                'category' => $message->category->value,
                'needs_action' => $message->needs_action,
                'has_attachments' => $message->has_attachments,
                'web_link' => $message->web_link,
                'received_at' => $message->received_at->toIso8601String(),
                'done' => $message->done_at !== null,
                'sorting' => $sortingSince !== null
                    && $message->sorted_by === InboxMessage::SORTED_BY_RULES
                    && $message->body !== null
                    && $message->created_at?->gte($sortingSince) === true,
                'customer' => $message->customer === null ? null : [
                    'id' => $message->customer->id,
                    'name' => $message->customer->name,
                ],
                'supplier' => $message->supplier === null ? null : [
                    'id' => $message->supplier->id,
                    'name' => $message->supplier->name,
                ],
                'partner_source' => $message->partner_source,
                'project' => $message->project === null ? null : [
                    'id' => $message->project->id,
                    'title' => $message->project->title,
                ],
                'project_source' => $message->project_source,
            ]),
            // Auswahlliste fürs Zuordnen von Hand – erst beim Öffnen des Dialogs geladen.
            'partners' => Inertia::optional(fn (): array => $this->partnerOptions()),
            'doneCount' => InboxMessage::query()->where('done_at', '>=', $doneSince)->count(),
            'showDone' => $showDone,
        ]);
    }
}
