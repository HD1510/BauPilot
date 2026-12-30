<?php

namespace App\Http\Controllers\Inbox;

use App\Enums\MailCategory;
use App\Http\Controllers\Controller;
use App\Jobs\SortInboxMessages;
use App\Models\InboxMessage;
use App\Models\Mailbox;
use App\Support\Inbox\InboxSync;
use App\Support\Inbox\MailboxException;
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

    public function update(Request $request, InboxMessage $message): RedirectResponse
    {
        Gate::authorize('update', InboxMessage::class);

        $validated = $request->validate([
            'done' => ['sometimes', 'boolean'],
            'category' => ['sometimes', Rule::enum(MailCategory::class)],
        ], [], ['category' => 'Kategorie']);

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

        return back();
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
