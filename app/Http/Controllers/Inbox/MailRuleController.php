<?php

namespace App\Http\Controllers\Inbox;

use App\Enums\MailCategory;
use App\Http\Controllers\Controller;
use App\Models\InboxMessage;
use App\Models\MailRule;
use App\Support\Inbox\InboxSync;
use App\Support\Inbox\RuleCategorizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Eigene Sortier-Regeln der Firma: welcher Absender oder welches Wort in
 * welche Kategorie gehört. Pflegen darf sie, wer die E-Mails bearbeitet
 * (admin und büro).
 */
class MailRuleController extends Controller
{
    private const MAX_RULES = 200;

    public function index(): Response
    {
        Gate::authorize('update', InboxMessage::class);

        return Inertia::render('inbox/rules', [
            'rules' => array_map(fn (MailRule $rule): array => [
                'id' => $rule->id,
                'kind' => $rule->kind,
                'pattern' => $rule->pattern,
                'category' => $rule->category->value,
            ], MailRule::prioritized()),
            'categories' => array_map(fn (MailCategory $category): array => [
                'value' => $category->value,
                'label' => $category->label(),
            ], MailCategory::cases()),
            // Zur Orientierung: was ohne eigene Regel schon erkannt wird.
            'builtin' => collect(RuleCategorizer::KEYWORDS)
                ->map(fn (array $keywords, string $category): array => [
                    'label' => MailCategory::from($category)->label(),
                    'keywords' => $keywords,
                ])
                ->values(),
        ]);
    }

    public function store(Request $request, InboxSync $sync): RedirectResponse
    {
        Gate::authorize('update', InboxMessage::class);

        $request->merge(['pattern' => MailRule::normalize((string) $request->input('pattern'))]);

        $validated = $request->validate([
            'kind' => ['required', Rule::in(MailRule::KINDS)],
            'pattern' => ['required', 'string', 'min:3', 'max:100'],
            'category' => ['required', Rule::enum(MailCategory::class)],
        ], [
            'pattern.required' => 'Bitte ein Wort oder einen Absender eingeben.',
            'pattern.min' => 'Mindestens 3 Zeichen – sonst trifft die Regel auf fast alles zu.',
            'pattern.max' => 'Höchstens 100 Zeichen.',
            'kind.*' => 'Bitte wählen, worauf die Regel achtet.',
            'category.*' => 'Bitte eine Kategorie wählen.',
        ]);

        $existing = MailRule::query()
            ->where('kind', $validated['kind'])
            ->where('pattern', $validated['pattern'])
            ->first();

        if ($existing === null && MailRule::query()->count() >= self::MAX_RULES) {
            return back()->withErrors(['pattern' => 'Es sind bereits '.self::MAX_RULES.' Regeln angelegt. Bitte zuerst nicht mehr benötigte entfernen.']);
        }

        // Dasselbe Muster noch einmal: die Regel zeigt künftig auf die neue Kategorie.
        $rule = $existing ?? new MailRule(['kind' => $validated['kind'], 'pattern' => $validated['pattern']]);
        $rule->category = MailCategory::from($validated['category']);
        $rule->created_by ??= $request->user()?->id;
        $rule->save();

        $moved = $sync->applyRules();

        return back()->with('success', 'Regel gespeichert.'.match ($moved) {
            0 => '',
            1 => ' 1 offene E-Mail neu eingeordnet.',
            default => " {$moved} offene E-Mails neu eingeordnet.",
        });
    }

    public function destroy(MailRule $rule): RedirectResponse
    {
        Gate::authorize('update', InboxMessage::class);

        $rule->delete();

        return back()->with('success', 'Regel entfernt. Bereits eingeordnete E-Mails bleiben, wo sie sind.');
    }
}
