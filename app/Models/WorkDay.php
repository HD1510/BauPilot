<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\TracksUserStamps;
use Carbon\CarbonImmutable;
use Database\Factories\WorkDayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein Tag der Arbeitszeitaufzeichnung: Beginn, Ende und Pause ergeben
 * die Istzeit; Feiertag, Urlaub, Krankheit und sonstige Abwesenheit
 * stehen in Stunden daneben. Summen und Saldo werden nie gespeichert,
 * sondern immer gerechnet (MonthSheet).
 *
 * @property int $id
 * @property int $company_id
 * @property int $employee_id
 * @property CarbonImmutable $work_date
 * @property string|null $starts_at
 * @property string|null $ends_at
 * @property numeric-string $break_hours
 * @property numeric-string $holiday_hours
 * @property numeric-string $vacation_hours
 * @property numeric-string $sick_hours
 * @property numeric-string $other_hours
 * @property string|null $note
 */
#[Fillable([
    'employee_id',
    'work_date',
    'starts_at',
    'ends_at',
    'break_hours',
    'holiday_hours',
    'vacation_hours',
    'sick_hours',
    'other_hours',
    'note',
])]
class WorkDay extends Model
{
    /** @use HasFactory<WorkDayFactory> */
    use BelongsToCompany, HasFactory, TracksUserStamps;

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'break_hours' => 'decimal:2',
            'holiday_hours' => 'decimal:2',
            'vacation_hours' => 'decimal:2',
            'sick_hours' => 'decimal:2',
            'other_hours' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Istzeit in Stunden: Ende minus Beginn minus Pause.
     */
    public function actualHours(): float
    {
        if ($this->starts_at === null || $this->ends_at === null) {
            return 0.0;
        }

        $minutes = self::minutes($this->ends_at) - self::minutes($this->starts_at);

        return max(0.0, round($minutes / 60 - (float) $this->break_hours, 2));
    }

    /**
     * „07:30" bzw. „07:30:00" → Minuten seit Mitternacht.
     */
    public static function minutes(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $hours * 60 + $minutes;
    }

    /**
     * Minuten seit Mitternacht → „07:30".
     */
    public static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
