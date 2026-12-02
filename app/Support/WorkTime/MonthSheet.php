<?php

namespace App\Support\WorkTime;

use App\Models\Assignment;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Models\Vacation;
use App\Models\WorkDay;
use Carbon\CarbonImmutable;

/**
 * Monatsblatt der Arbeitszeitaufzeichnung — so, wie es bisher als
 * Excel-Blatt je Mitarbeiter geführt wurde: je Tag Beginn, Ende, Pause
 * und Abwesenheiten, je Woche Summe gegen Soll, am Ende der Monatssaldo.
 *
 * Gespeichert wird nur, was jemand eingetragen hat. Feiertage und
 * eingetragener Urlaub zählen von selbst mit den Sollstunden des Tages;
 * Summen und Saldo werden immer gerechnet.
 */
final class MonthSheet
{
    private const WEEKDAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

    /**
     * @return array{
     *     month: string,
     *     days: list<array<string, mixed>>,
     *     totals: array{actual: float, holiday: float, vacation: float, sick: float, other: float, total: float, target: float, diff: float},
     *     missing: int,
     *     weekly_target: float
     * }
     */
    public function build(Employee $employee, CarbonImmutable $month, CarbonImmutable $today): array
    {
        $first = $month->startOfMonth();
        $last = $month->endOfMonth()->startOfDay();

        $recorded = $this->recorded($employee, $first, $last);
        $vacations = $this->vacationDays($employee, $first, $last);
        $holidays = AustrianHolidays::forYear($first->year);
        $targets = $employee->targetHours();

        $days = [];
        $totals = ['actual' => 0.0, 'holiday' => 0.0, 'vacation' => 0.0, 'sick' => 0.0, 'other' => 0.0, 'total' => 0.0, 'target' => 0.0, 'diff' => 0.0];
        $week = ['total' => 0.0, 'target' => 0.0];
        $missing = 0;

        for ($day = $first; $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
            $date = $day->toDateString();
            $weekday = $day->dayOfWeekIso - 1;
            $target = $this->employedOn($employee, $date) ? $targets[$weekday] : 0.0;
            $holidayName = $holidays[$date] ?? null;
            $entry = $recorded[$date] ?? null;

            $row = $entry !== null
                ? $this->recordedRow($entry)
                : $this->automaticRow($target, $holidayName !== null, isset($vacations[$date]));

            $total = round($row['actual'] + $row['holiday'] + $row['vacation'] + $row['sick'] + $row['other'], 2);
            $isMissing = $entry === null && $total <= 0.0 && $target > 0.0 && $date < $today->toDateString();
            $missing += $isMissing ? 1 : 0;

            $week['total'] += $total;
            $week['target'] += $target;

            foreach (['actual', 'holiday', 'vacation', 'sick', 'other'] as $column) {
                $totals[$column] += $row[$column];
            }

            $totals['total'] += $total;
            $totals['target'] += $target;

            // Wochensumme steht am Sonntag bzw. am letzten Tag des Monats.
            $weekEnds = $weekday === 6 || $day->equalTo($last);

            $days[] = [
                ...$row,
                'date' => $date,
                'weekday' => self::WEEKDAYS[$weekday],
                'weekend' => $weekday >= 5,
                'holiday_name' => $holidayName,
                'vacation_note' => $vacations[$date] ?? null,
                'on_vacation' => isset($vacations[$date]),
                'total' => $total,
                'target' => $target,
                'recorded' => $entry !== null,
                'missing' => $isMissing,
                'week' => $weekEnds ? [
                    'total' => round($week['total'], 2),
                    'target' => round($week['target'], 2),
                    'diff' => round($week['total'] - $week['target'], 2),
                ] : null,
            ];

            if ($weekEnds) {
                $week = ['total' => 0.0, 'target' => 0.0];
            }
        }

        $totals['diff'] = $totals['total'] - $totals['target'];

        foreach ($totals as $column => $value) {
            $totals[$column] = round($value, 2);
        }

        return [
            'month' => $first->format('Y-m'),
            'days' => $days,
            'totals' => $totals,
            'missing' => $missing,
            'weekly_target' => round(array_sum($targets), 2),
        ];
    }

    /**
     * Vorschläge für noch leere Tage bis heute: Wer in den Zeiten
     * Projektstunden hat, bekommt genau diese; wer nur eingeteilt war,
     * die Sollstunden des Tages. Beginn ist der übliche Arbeitsbeginn,
     * ab sechs Stunden kommt eine halbe Stunde Pause dazu. Die
     * Anmerkung nennt die Baustellen aus der Einteilung.
     *
     * @return array<string, array{starts_at: string, ends_at: string, break_hours: float, note: string|null}>
     */
    public function proposals(Employee $employee, CarbonImmutable $month, CarbonImmutable $today): array
    {
        $first = $month->startOfMonth();
        $last = $month->endOfMonth()->startOfDay();
        $until = $last->lessThan($today) ? $last : $today;

        if ($until->lessThan($first)) {
            return [];
        }

        $recorded = $this->recorded($employee, $first, $last);
        $vacations = $this->vacationDays($employee, $first, $last);
        $holidays = AustrianHolidays::forYear($first->year);
        $targets = $employee->targetHours();
        $projectHours = $this->projectHours($employee, $first, $until);
        $sites = $this->sites($employee, $first, $until);
        $start = WorkDay::minutes($employee->work_start);

        $proposals = [];

        for ($day = $first; $day->lessThanOrEqualTo($until); $day = $day->addDay()) {
            $date = $day->toDateString();

            if (isset($recorded[$date]) || isset($vacations[$date]) || isset($holidays[$date])) {
                continue;
            }

            $target = $targets[$day->dayOfWeekIso - 1];
            $hours = $projectHours[$date]['hours'] ?? 0.0;

            if ($hours <= 0.0 && isset($sites[$date])) {
                $hours = $target > 0.0 ? $target : $employee->regularDayHours();
            }

            if ($hours <= 0.0) {
                continue;
            }

            $break = $hours >= 6.0 ? 0.5 : 0.0;
            $end = min(23 * 60 + 59, $start + (int) round(($hours + $break) * 60));
            $note = $sites[$date] ?? ($projectHours[$date]['projects'] ?? null);

            $proposals[$date] = [
                'starts_at' => WorkDay::clock($start),
                'ends_at' => WorkDay::clock($end),
                'break_hours' => $break,
                'note' => $note === null ? null : mb_substr($note, 0, 255),
            ];
        }

        return $proposals;
    }

    /**
     * @return array<string, WorkDay>
     */
    private function recorded(Employee $employee, CarbonImmutable $first, CarbonImmutable $last): array
    {
        $rows = [];

        $entries = WorkDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $first->toDateString())
            ->whereDate('work_date', '<=', $last->toDateString())
            ->get();

        foreach ($entries as $entry) {
            $rows[$entry->work_date->toDateString()] = $entry;
        }

        return $rows;
    }

    /**
     * Urlaubstage des Mitarbeiters im Zeitraum, je Tag die Notiz.
     *
     * @return array<string, string>
     */
    private function vacationDays(Employee $employee, CarbonImmutable $first, CarbonImmutable $last): array
    {
        $days = [];

        $vacations = Vacation::query()
            ->where('employee_id', $employee->id)
            ->whereDate('starts_on', '<=', $last->toDateString())
            ->whereDate('ends_on', '>=', $first->toDateString())
            ->get();

        foreach ($vacations as $vacation) {
            $from = CarbonImmutable::parse($vacation->starts_on->toDateString());
            $to = CarbonImmutable::parse($vacation->ends_on->toDateString());

            for ($day = $from->max($first); $day->lessThanOrEqualTo($to->min($last)); $day = $day->addDay()) {
                $days[$day->toDateString()] = (string) $vacation->notes;
            }
        }

        return $days;
    }

    /**
     * Projektstunden aus den Zeiten je Tag samt Projektnamen.
     *
     * @return array<string, array{hours: float, projects: string}>
     */
    private function projectHours(Employee $employee, CarbonImmutable $first, CarbonImmutable $until): array
    {
        $days = [];

        $entries = TimeEntry::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $first->toDateString())
            ->whereDate('work_date', '<=', $until->toDateString())
            ->with('project:id,title')
            ->orderBy('id')
            ->get();

        foreach ($entries as $entry) {
            $date = $entry->work_date->toDateString();
            $title = (string) $entry->project?->title;
            $known = $days[$date] ?? ['hours' => 0.0, 'projects' => ''];
            $projects = $known['projects'];

            if ($title !== '' && ! in_array($title, explode(', ', $projects), true)) {
                $projects = $projects === '' ? $title : "{$projects}, {$title}";
            }

            $days[$date] = ['hours' => $known['hours'] + (float) $entry->hours, 'projects' => $projects];
        }

        return $days;
    }

    /**
     * Baustellen aus der Einteilung je Tag, als eine Zeile.
     *
     * @return array<string, string>
     */
    private function sites(Employee $employee, CarbonImmutable $first, CarbonImmutable $until): array
    {
        $days = [];

        $assignments = Assignment::query()
            ->whereHas('employees', fn ($query) => $query->whereKey($employee->id))
            ->whereDate('work_date', '>=', $first->toDateString())
            ->whereDate('work_date', '<=', $until->toDateString())
            ->with('project:id,title,site_address')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        foreach ($assignments as $assignment) {
            $date = $assignment->work_date->toDateString();
            // Adressen stehen mehrzeilig im Projekt — hier auf eine Zeile.
            $label = trim((string) preg_replace('/\s+/', ' ', $assignment->label()));

            if ($label === '') {
                continue;
            }

            $days[$date] = isset($days[$date]) ? "{$days[$date]}, {$label}" : $label;
        }

        return $days;
    }

    private function employedOn(Employee $employee, string $date): bool
    {
        if ($employee->started_on !== null && $date < $employee->started_on->toDateString()) {
            return false;
        }

        return $employee->ended_on === null || $date <= $employee->ended_on->toDateString();
    }

    /**
     * @return array{starts_at: string|null, ends_at: string|null, break_hours: float, actual: float, holiday: float, vacation: float, sick: float, other: float, note: string|null}
     */
    private function recordedRow(WorkDay $entry): array
    {
        return [
            'starts_at' => $entry->starts_at === null ? null : substr($entry->starts_at, 0, 5),
            'ends_at' => $entry->ends_at === null ? null : substr($entry->ends_at, 0, 5),
            'break_hours' => (float) $entry->break_hours,
            'actual' => $entry->actualHours(),
            'holiday' => (float) $entry->holiday_hours,
            'vacation' => (float) $entry->vacation_hours,
            'sick' => (float) $entry->sick_hours,
            'other' => (float) $entry->other_hours,
            'note' => $entry->note,
        ];
    }

    /**
     * Ohne Eintrag: Ein Feiertag zählt mit den Sollstunden, sonst ein
     * eingetragener Urlaub.
     *
     * @return array{starts_at: string|null, ends_at: string|null, break_hours: float, actual: float, holiday: float, vacation: float, sick: float, other: float, note: string|null}
     */
    private function automaticRow(float $target, bool $holiday, bool $vacation): array
    {
        return [
            'starts_at' => null,
            'ends_at' => null,
            'break_hours' => 0.0,
            'actual' => 0.0,
            'holiday' => $holiday ? $target : 0.0,
            'vacation' => ! $holiday && $vacation ? $target : 0.0,
            'sick' => 0.0,
            'other' => 0.0,
            'note' => null,
        ];
    }
}
