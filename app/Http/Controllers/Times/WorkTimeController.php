<?php

namespace App\Http\Controllers\Times;

use App\Enums\CompanyRole;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Models\User;
use App\Models\WorkDay;
use App\Support\Tenancy\CompanyContext;
use App\Support\WorkTime\MonthSheet;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Arbeitszeitaufzeichnung: je Mitarbeiter ein Monatsblatt mit Beginn,
 * Ende, Pause und Abwesenheiten — wie bisher im Excel-Blatt, nur dass
 * Feiertage, Urlaub, Summen und Saldo von selbst stimmen.
 */
class WorkTimeController extends Controller
{
    private const MONTHS = ['Jänner', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    private const HOUR_COLUMNS = ['break_hours', 'holiday_hours', 'vacation_hours', 'sick_hours', 'other_hours'];

    public function __construct(private MonthSheet $sheets) {}

    /**
     * Monatsübersicht aller Mitarbeiter. Die Baustelle landet direkt
     * auf dem eigenen Blatt.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', WorkDay::class);

        $user = $this->user($request);
        $month = $this->month($request);
        $today = CarbonImmutable::today();

        if (! $this->manages($user)) {
            $own = Employee::query()->where('user_id', $user->id)->first();

            if ($own !== null) {
                return redirect("/work-times/{$own->id}?month=".$month->format('Y-m'));
            }

            return Inertia::render('work-times/index', [
                'month' => $this->monthProps($month),
                'rows' => [],
                'unlinked' => true,
            ]);
        }

        $rows = [];

        foreach (Employee::query()->where('active', true)->orderBy('name')->get() as $employee) {
            $sheet = $this->sheets->build($employee, $month, $today);

            $rows[] = [
                'id' => $employee->id,
                'name' => $employee->name,
                'total' => $sheet['totals']['total'],
                'target' => $sheet['totals']['target'],
                'diff' => $sheet['totals']['diff'],
                'missing' => $sheet['missing'],
            ];
        }

        return Inertia::render('work-times/index', [
            'month' => $this->monthProps($month),
            'rows' => $rows,
            'unlinked' => false,
        ]);
    }

    public function show(Request $request, Employee $employee): Response
    {
        $user = $this->user($request);
        $this->authorizeView($user, $employee);

        $month = $this->month($request);
        $today = CarbonImmutable::today();
        $manages = $this->manages($user);
        $canBookOvertime = Gate::allows('create', OvertimeEntry::class);

        return Inertia::render('work-times/show', [
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->name,
                'started_on' => $employee->started_on?->toDateString(),
            ],
            'month' => $this->monthProps($month),
            'sheet' => $this->sheets->build($employee, $month, $today),
            'fillable' => $manages ? count($this->sheets->proposals($employee, $month, $today)) : 0,
            'schedule' => [
                'target_hours' => $employee->targetHours(),
                'work_start' => substr($employee->work_start, 0, 5),
            ],
            'canWrite' => $manages,
            // Überstunden sind Lohndaten — nur mit Finanz-Recht sichtbar.
            'overtime' => $canBookOvertime ? [
                'booked' => $this->bookedOvertime($employee, $month),
            ] : null,
            'employees' => $manages
                ? Employee::query()->where('active', true)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Employee $other): array => ['id' => $other->id, 'name' => $other->name])->values()
                : [],
        ]);
    }

    /**
     * Monatsblatt als Druckansicht — über den Browser ausdrucken oder
     * als PDF speichern, mit Unterschriftszeilen.
     */
    public function print(Request $request, Employee $employee): View
    {
        $this->authorizeView($this->user($request), $employee);

        $month = $this->month($request);

        return view('work-times.print', [
            'company' => app(CompanyContext::class)->requireCompany()->name,
            'employee' => $employee,
            'monthLabel' => self::MONTHS[$month->month - 1].' '.$month->year,
            'sheet' => $this->sheets->build($employee, $month, CarbonImmutable::today()),
        ]);
    }

    /**
     * Einen Tag speichern. Eine ganz geleerte Zeile wird entfernt —
     * dann gelten wieder Feiertag bzw. Urlaub von selbst.
     */
    public function updateDay(Request $request, Employee $employee, string $date): RedirectResponse
    {
        Gate::authorize('create', WorkDay::class);

        $day = $this->day($date);

        $validated = $request->validate([
            'starts_at' => ['nullable', 'date_format:H:i', 'required_with:ends_at'],
            'ends_at' => ['nullable', 'date_format:H:i', 'required_with:starts_at', 'after:starts_at'],
            'break_hours' => ['nullable', 'numeric', 'min:0', 'max:12'],
            'holiday_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'vacation_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'sick_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'other_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'ends_at.after' => 'Das Ende muss nach dem Beginn liegen.',
            'starts_at.required_with' => 'Bitte auch den Beginn eintragen.',
            'ends_at.required_with' => 'Bitte auch das Ende eintragen.',
        ], [
            'starts_at' => 'Beginn', 'ends_at' => 'Ende', 'break_hours' => 'Pause',
            'holiday_hours' => 'Feiertag', 'vacation_hours' => 'Urlaub', 'sick_hours' => 'Krank',
            'other_hours' => 'sonstige Abwesenheit', 'note' => 'Anmerkung',
        ]);

        $attributes = [
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'note' => $validated['note'] ?? null,
        ];

        foreach (self::HOUR_COLUMNS as $column) {
            $attributes[$column] = round((float) ($validated[$column] ?? 0), 2);
        }

        if ($attributes['starts_at'] !== null && $attributes['ends_at'] !== null) {
            $worked = (WorkDay::minutes($attributes['ends_at']) - WorkDay::minutes($attributes['starts_at'])) / 60;

            if ($attributes['break_hours'] > $worked) {
                throw ValidationException::withMessages(['break_hours' => 'Die Pause ist länger als die Arbeitszeit.']);
            }
        }

        $existing = $this->entry($employee, $day);

        if ($this->isEmpty($attributes)) {
            $existing?->delete();

            return back();
        }

        if ($existing !== null) {
            $existing->update($attributes);
        } else {
            WorkDay::create([...$attributes, 'employee_id' => $employee->id, 'work_date' => $day->toDateString()]);
        }

        return back();
    }

    public function destroyDay(Employee $employee, string $date): RedirectResponse
    {
        Gate::authorize('create', WorkDay::class);

        $this->entry($employee, $this->day($date))?->delete();

        return back();
    }

    /**
     * Leere Tage aus Einteilung und Zeiten vorausfüllen.
     */
    public function fill(Request $request, Employee $employee): RedirectResponse
    {
        Gate::authorize('create', WorkDay::class);

        $proposals = $this->sheets->proposals($employee, $this->month($request), CarbonImmutable::today());

        DB::transaction(function () use ($proposals, $employee): void {
            foreach ($proposals as $date => $proposal) {
                WorkDay::create([...$proposal, 'employee_id' => $employee->id, 'work_date' => $date]);
            }
        });

        $count = count($proposals);

        return back()->with(
            $count > 0 ? 'success' : 'error',
            $count > 0
                ? "{$count} ".($count === 1 ? 'Tag' : 'Tage').' ausgefüllt — bitte kurz kontrollieren.'
                : 'Nichts auszufüllen — für die leeren Tage gibt es weder Einteilung noch Zeiten.',
        );
    }

    /**
     * Sollstunden je Wochentag und üblicher Arbeitsbeginn.
     */
    public function schedule(Request $request, Employee $employee): RedirectResponse
    {
        Gate::authorize('create', WorkDay::class);

        $validated = $request->validate([
            'target_hours' => ['required', 'array', 'size:7'],
            'target_hours.*' => ['required', 'numeric', 'min:0', 'max:24'],
            'work_start' => ['required', 'date_format:H:i'],
        ], [], ['target_hours.*' => 'Sollstunden', 'work_start' => 'Arbeitsbeginn']);

        $hours = [];

        foreach ($validated['target_hours'] as $value) {
            $hours[] = round((float) $value, 2);
        }

        $employee->update(['target_hours' => $hours, 'work_start' => $validated['work_start']]);

        return back()->with('success', 'Sollzeiten gespeichert.');
    }

    /**
     * Monatssaldo ins Überstundenkonto des Mitarbeiters übernehmen.
     */
    public function bookOvertime(Request $request, Employee $employee): RedirectResponse
    {
        Gate::authorize('create', OvertimeEntry::class);

        $month = $this->month($request);
        $diff = $this->sheets->build($employee, $month, CarbonImmutable::today())['totals']['diff'];

        OvertimeEntry::query()->updateOrCreate(
            [
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'year' => $month->year,
                'month' => $month->month,
            ],
            ['hours' => $diff, 'note' => 'Aus der Arbeitszeitaufzeichnung'],
        );

        return back()->with('success', sprintf(
            'Saldo %s h für %s ins Überstundenkonto übernommen.',
            str_replace('.', ',', sprintf('%+.2f', $diff)),
            self::MONTHS[$month->month - 1].' '.$month->year,
        ));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function manages(User $user): bool
    {
        return in_array($user->currentRole(), [CompanyRole::Admin, CompanyRole::Office], true);
    }

    /**
     * Büro und Admin sehen alle Blätter, alle anderen nur das eigene.
     */
    private function authorizeView(User $user, Employee $employee): void
    {
        Gate::authorize('viewAny', WorkDay::class);

        abort_unless($this->manages($user) || $employee->user_id === $user->id, 403);
    }

    private function month(Request $request): CarbonImmutable
    {
        $value = (string) $request->input('month', '');

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1) {
            return CarbonImmutable::parse("{$value}-01")->startOfDay();
        }

        return CarbonImmutable::today()->startOfMonth();
    }

    private function day(string $date): CarbonImmutable
    {
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && strtotime($date) !== false, 404);

        $day = CarbonImmutable::parse($date)->startOfDay();

        abort_unless($day->toDateString() === $date, 404);

        return $day;
    }

    private function entry(Employee $employee, CarbonImmutable $day): ?WorkDay
    {
        return WorkDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $day->toDateString())
            ->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function isEmpty(array $attributes): bool
    {
        if ($attributes['starts_at'] !== null || $attributes['ends_at'] !== null) {
            return false;
        }

        if (trim((string) $attributes['note']) !== '') {
            return false;
        }

        foreach (self::HOUR_COLUMNS as $column) {
            if ($attributes[$column] > 0) {
                return false;
            }
        }

        return true;
    }

    private function bookedOvertime(Employee $employee, CarbonImmutable $month): ?float
    {
        $entry = OvertimeEntry::query()
            ->where('employee_id', $employee->id)
            ->where('year', $month->year)
            ->where('month', $month->month)
            ->first();

        return $entry === null ? null : (float) $entry->hours;
    }

    /**
     * @return array{value: string, label: string, previous: string, next: string, current: string}
     */
    private function monthProps(CarbonImmutable $month): array
    {
        return [
            'value' => $month->format('Y-m'),
            'label' => self::MONTHS[$month->month - 1].' '.$month->year,
            'previous' => $month->subMonthNoOverflow()->format('Y-m'),
            'next' => $month->addMonthNoOverflow()->format('Y-m'),
            'current' => CarbonImmutable::today()->format('Y-m'),
        ];
    }
}
