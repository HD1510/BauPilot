<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasLockVersion;
use App\Models\Concerns\TracksUserStamps;
use App\Models\Contracts\HasDocuments;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Mitarbeiter — auch ohne Benutzerkonto (Architekturblatt 4.3).
 *
 * @property int $id
 * @property int $company_id
 * @property string $name
 * @property string|null $address
 * @property Carbon|null $birth_date
 * @property Carbon|null $started_on
 * @property Carbon|null $ended_on
 * @property string|null $social_security_number
 * @property string|null $iban
 * @property numeric-string|null $overtime_rate
 * @property numeric-string|null $calc_hourly_rate
 * @property int|null $user_id
 * @property bool $active
 * @property bool $plannable
 * @property string|null $notes
 * @property array<int, mixed>|null $target_hours
 * @property string $work_start
 * @property int $lock_version
 */
#[Fillable([
    'name',
    'address',
    'birth_date',
    'started_on',
    'ended_on',
    'social_security_number',
    'iban',
    'overtime_rate',
    'calc_hourly_rate',
    'user_id',
    'active',
    'plannable',
    'notes',
    'target_hours',
    'work_start',
])]
class Employee extends Model implements HasDocuments
{
    /** @use HasFactory<EmployeeFactory> */
    use BelongsToCompany, HasFactory, HasLockVersion, TracksUserStamps;

    /** @var list<float> Mo–So */
    public const DEFAULT_TARGET_HOURS = [10.0, 10.0, 10.0, 10.0, 0.0, 0.0, 0.0];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'started_on' => 'date',
            'ended_on' => 'date',
            'overtime_rate' => 'decimal:2',
            'calc_hourly_rate' => 'decimal:2',
            'active' => 'boolean',
            'plannable' => 'boolean',
            'target_hours' => 'array',
            'lock_version' => 'integer',
        ];
    }

    /** @return MorphMany<Document, $this> */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Vacation, $this> */
    public function vacations(): HasMany
    {
        return $this->hasMany(Vacation::class);
    }

    /** @return HasMany<TimeEntry, $this> */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    /** @return HasMany<WorkDay, $this> */
    public function workDays(): HasMany
    {
        return $this->hasMany(WorkDay::class);
    }

    /**
     * Sollstunden je Wochentag, Montag bis Sonntag. Ohne eigene
     * Einstellung gilt die Vier-Tage-Woche: Mo–Do je 10 Stunden.
     *
     * @return list<float>
     */
    public function targetHours(): array
    {
        $stored = $this->target_hours;

        if (! is_array($stored) || count($stored) !== 7) {
            return self::DEFAULT_TARGET_HOURS;
        }

        $hours = [];

        foreach ($stored as $value) {
            $hours[] = is_numeric($value) ? (float) $value : 0.0;
        }

        return $hours;
    }

    /**
     * Übliche Länge eines Arbeitstags — für Tage ohne Soll (z. B. ein
     * gearbeiteter Freitag in der Vier-Tage-Woche).
     */
    public function regularDayHours(): float
    {
        $longest = 0.0;

        foreach ($this->targetHours() as $hours) {
            $longest = max($longest, $hours);
        }

        return $longest > 0 ? $longest : 8.0;
    }

    /** @return HasMany<OvertimeEntry, $this> */
    public function overtimeEntries(): HasMany
    {
        return $this->hasMany(OvertimeEntry::class);
    }

    /** @return HasMany<OvertimePayout, $this> */
    public function overtimePayouts(): HasMany
    {
        return $this->hasMany(OvertimePayout::class);
    }
}
