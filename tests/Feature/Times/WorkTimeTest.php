<?php

use App\Enums\CompanyRole;
use App\Models\Assignment;
use App\Models\Company;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\Vacation;
use App\Models\WorkDay;
use App\Support\Tenancy\CompanyContext;
use App\Support\WorkTime\AustrianHolidays;
use App\Support\WorkTime\MonthSheet;
use Carbon\CarbonImmutable;

/**
 * Arbeitszeitaufzeichnung: Monatsblatt je Mitarbeiter — Beginn, Ende,
 * Pause, Abwesenheiten, Wochensumme gegen Soll und Monatssaldo.
 */
afterEach(function () {
    app(CompanyContext::class)->clear();
});

/**
 * @return array{0: Company, 1: Employee}
 */
function workTimeSetup(CompanyRole $role = CompanyRole::Office): array
{
    [$user, $company] = actingMember($role);
    app(CompanyContext::class)->set($company);
    $employee = Employee::factory()->create(['company_id' => $company->id, 'name' => 'Bauer Ferenc']);
    app(CompanyContext::class)->clear();

    return [$company, $employee, $user];
}

test('das monatsblatt rechnet wie das bisherige excel-blatt', function () {
    $this->travelTo('2026-12-01 09:00');
    [$company, $employee] = workTimeSetup();
    app(CompanyContext::class)->set($company);

    // November 2026 wie im Blatt: Mo–Do 7:00–17:30 mit ½ h Pause, am
    // 26. nur bis 16:00, dafür am Freitag, 27., zusätzlich gearbeitet.
    $days = ['02', '03', '04', '05', '09', '10', '11', '12', '16', '17', '18', '19', '23', '24', '25', '26', '27', '30'];

    foreach ($days as $day) {
        WorkDay::factory()->create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'work_date' => "2026-11-{$day}",
            'starts_at' => '07:00',
            'ends_at' => $day === '26' ? '16:00' : '17:30',
            'break_hours' => '0.5',
        ]);
    }

    $sheet = app(MonthSheet::class)->build($employee, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::today());
    app(CompanyContext::class)->clear();

    $weeks = collect($sheet['days'])->pluck('week', 'date')->filter()->all();

    expect($sheet['totals']['total'])->toBe(178.5)
        ->and($sheet['totals']['target'])->toBe(170.0)
        ->and($sheet['totals']['diff'])->toBe(8.5)
        ->and($sheet['weekly_target'])->toBe(40.0)
        ->and($sheet['missing'])->toBe(0)
        // Sonntag, 1.11.: angebrochene Woche ohne Soll.
        ->and($weeks['2026-11-01'])->toBe(['total' => 0.0, 'target' => 0.0, 'diff' => 0.0])
        ->and($weeks['2026-11-08'])->toBe(['total' => 40.0, 'target' => 40.0, 'diff' => 0.0])
        ->and($weeks['2026-11-29'])->toBe(['total' => 48.5, 'target' => 40.0, 'diff' => 8.5])
        ->and($weeks['2026-11-30'])->toBe(['total' => 10.0, 'target' => 10.0, 'diff' => 0.0]);
});

test('feiertage und eingetragener urlaub zählen von selbst mit den sollstunden', function () {
    $this->travelTo('2026-11-02 09:00');
    [$company, $employee] = workTimeSetup();
    app(CompanyContext::class)->set($company);
    Vacation::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'starts_on' => '2026-10-19',
        'ends_on' => '2026-10-23',
        'notes' => 'Kur',
    ]);

    $sheet = app(MonthSheet::class)->build($employee, CarbonImmutable::parse('2026-10-01'), CarbonImmutable::today());
    app(CompanyContext::class)->clear();
    $days = collect($sheet['days'])->keyBy('date');

    // Nationalfeiertag am Montag, 26.10.
    expect($days['2026-10-26']['holiday'])->toBe(10.0)
        ->and($days['2026-10-26']['holiday_name'])->toBe('Nationalfeiertag')
        ->and($days['2026-10-26']['missing'])->toBeFalse()
        // Urlaub Mo–Do zählt je 10 h, der freie Freitag nichts.
        ->and($days['2026-10-19']['vacation'])->toBe(10.0)
        ->and($days['2026-10-22']['vacation'])->toBe(10.0)
        ->and($days['2026-10-23']['vacation'])->toBe(0.0)
        ->and($sheet['totals']['vacation'])->toBe(40.0)
        ->and($sheet['totals']['holiday'])->toBe(10.0)
        // Ein Arbeitstag ohne jeden Eintrag fehlt.
        ->and($days['2026-10-05']['missing'])->toBeTrue();
});

test('die beweglichen feiertage stimmen', function () {
    expect(AustrianHolidays::easterSunday(2026)->toDateString())->toBe('2026-04-05')
        ->and(AustrianHolidays::name(CarbonImmutable::parse('2026-04-06')))->toBe('Ostermontag')
        ->and(AustrianHolidays::name(CarbonImmutable::parse('2026-05-14')))->toBe('Christi Himmelfahrt')
        ->and(AustrianHolidays::name(CarbonImmutable::parse('2026-05-25')))->toBe('Pfingstmontag')
        ->and(AustrianHolidays::name(CarbonImmutable::parse('2026-06-04')))->toBe('Fronleichnam')
        ->and(AustrianHolidays::name(CarbonImmutable::parse('2026-12-08')))->toBe('Mariä Empfängnis')
        ->and(AustrianHolidays::name(CarbonImmutable::parse('2026-12-09')))->toBeNull();
});

test('ein tag wird gespeichert, geändert und beim leeren wieder entfernt', function () {
    [, $employee] = workTimeSetup();

    $this->put("/work-times/{$employee->id}/days/2026-11-02", [
        'starts_at' => '07:00', 'ends_at' => '17:30', 'break_hours' => 0.5, 'note' => 'Wiener Neustadt',
    ])->assertSessionHasNoErrors();

    $day = WorkDay::withoutGlobalScopes()->sole();

    expect($day->actualHours())->toBe(10.0)
        ->and($day->note)->toBe('Wiener Neustadt');

    // Zweites Speichern ändert denselben Tag statt einen zweiten anzulegen.
    $this->put("/work-times/{$employee->id}/days/2026-11-02", [
        'starts_at' => '07:00', 'ends_at' => '16:00', 'break_hours' => 0.5,
    ])->assertSessionHasNoErrors();

    expect(WorkDay::withoutGlobalScopes()->count())->toBe(1)
        ->and($day->refresh()->actualHours())->toBe(8.5);

    // Alles geleert: Die Zeile verschwindet.
    $this->put("/work-times/{$employee->id}/days/2026-11-02", ['break_hours' => 0])
        ->assertSessionHasNoErrors();

    expect(WorkDay::withoutGlobalScopes()->count())->toBe(0);
});

test('unsinnige zeiten werden abgelehnt', function () {
    [, $employee] = workTimeSetup();

    $this->put("/work-times/{$employee->id}/days/2026-11-02", ['starts_at' => '17:00', 'ends_at' => '07:00'])
        ->assertSessionHasErrors('ends_at');
    $this->put("/work-times/{$employee->id}/days/2026-11-02", ['starts_at' => '07:00'])
        ->assertSessionHasErrors('ends_at');
    $this->put("/work-times/{$employee->id}/days/2026-11-02", ['starts_at' => '07:00', 'ends_at' => '08:00', 'break_hours' => 2])
        ->assertSessionHasErrors('break_hours');
    $this->put("/work-times/{$employee->id}/days/2026-13-45", ['sick_hours' => 10])->assertNotFound();

    expect(WorkDay::withoutGlobalScopes()->count())->toBe(0);
});

test('ausfüllen übernimmt projektstunden aus den zeiten und baustellen aus der einteilung', function () {
    $this->travelTo('2026-11-20 18:00');
    [$company, $employee] = workTimeSetup();
    app(CompanyContext::class)->set($company);
    $project = Project::factory()->create(['company_id' => $company->id, 'title' => 'BV Pottendorf', 'site_address' => "Hauptstraße 1\n2700 Wiener Neustadt"]);

    // Mo 16.: eingeteilt, keine Zeiten → Sollstunden.
    $monday = Assignment::factory()->create(['company_id' => $company->id, 'work_date' => '2026-11-16', 'project_id' => $project->id, 'site' => null]);
    $monday->employees()->sync([$employee->id]);

    // Di 17.: eingeteilt und 8,5 Projektstunden → genau diese.
    $tuesday = Assignment::factory()->create(['company_id' => $company->id, 'work_date' => '2026-11-17', 'project_id' => null, 'site' => 'Hochwolkersdorf']);
    $tuesday->employees()->sync([$employee->id]);
    TimeEntry::factory()->create(['company_id' => $company->id, 'project_id' => $project->id, 'employee_id' => $employee->id, 'work_date' => '2026-11-17', 'hours' => '8.5']);

    // Mi 18.: schon eingetragen → bleibt unangetastet.
    WorkDay::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'work_date' => '2026-11-18', 'starts_at' => '06:00', 'ends_at' => '12:00', 'break_hours' => '0']);
    $wednesday = Assignment::factory()->create(['company_id' => $company->id, 'work_date' => '2026-11-18', 'site' => 'Lager']);
    $wednesday->employees()->sync([$employee->id]);

    // Fr 20.: eingeteilt an einem Tag ohne Soll → üblicher Arbeitstag.
    $friday = Assignment::factory()->create(['company_id' => $company->id, 'work_date' => '2026-11-20', 'site' => 'Lager']);
    $friday->employees()->sync([$employee->id]);

    // Mo 23.: liegt in der Zukunft → wird nicht vorausgefüllt.
    $future = Assignment::factory()->create(['company_id' => $company->id, 'work_date' => '2026-11-23', 'site' => 'Lager']);
    $future->employees()->sync([$employee->id]);
    app(CompanyContext::class)->clear();

    $this->post("/work-times/{$employee->id}/fill", ['month' => '2026-11'])
        ->assertSessionHas('success', '3 Tage ausgefüllt — bitte kurz kontrollieren.');

    $days = WorkDay::withoutGlobalScopes()->orderBy('work_date')->get()
        ->mapWithKeys(fn (WorkDay $day) => [$day->work_date->toDateString() => [
            substr((string) $day->starts_at, 0, 5), substr((string) $day->ends_at, 0, 5), (float) $day->break_hours, $day->note,
        ]])->all();

    expect($days)->toBe([
        '2026-11-16' => ['07:00', '17:30', 0.5, 'Hauptstraße 1 2700 Wiener Neustadt'],
        '2026-11-17' => ['07:00', '16:00', 0.5, 'Hochwolkersdorf'],
        '2026-11-18' => ['06:00', '12:00', 0.0, null],
        '2026-11-20' => ['07:00', '17:30', 0.5, 'Lager'],
    ]);

    // Zweiter Klick: nichts mehr offen.
    $this->post("/work-times/{$employee->id}/fill", ['month' => '2026-11'])->assertSessionHas('error');
});

test('sollzeiten je wochentag lassen sich ändern', function () {
    [$company, $employee] = workTimeSetup();

    $this->patch("/work-times/{$employee->id}/schedule", [
        'target_hours' => [8, 8, 8, 8, 6.5, 0, 0],
        'work_start' => '06:30',
    ])->assertSessionHas('success');

    app(CompanyContext::class)->set($company);
    $employee->refresh();

    expect($employee->targetHours())->toBe([8.0, 8.0, 8.0, 8.0, 6.5, 0.0, 0.0])
        ->and(substr($employee->work_start, 0, 5))->toBe('06:30');

    $sheet = app(MonthSheet::class)->build($employee, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-01'));

    expect($sheet['weekly_target'])->toBe(38.5);
});

test('der monatssaldo wandert ins überstundenkonto', function () {
    $this->travelTo('2026-12-01 09:00');
    [$company, $employee] = workTimeSetup(CompanyRole::Admin);

    // Ein einziger Tag gearbeitet: 10 h gegen 170 h Soll.
    $this->put("/work-times/{$employee->id}/days/2026-11-02", ['starts_at' => '07:00', 'ends_at' => '17:30', 'break_hours' => 0.5]);
    $this->post("/work-times/{$employee->id}/overtime", ['month' => '2026-11'])->assertSessionHas('success');

    $entry = OvertimeEntry::withoutGlobalScopes()->sole();

    expect((float) $entry->hours)->toBe(-160.0)
        ->and($entry->year)->toBe(2026)
        ->and($entry->month)->toBe(11);

    // Nochmals buchen ersetzt den Monat, statt ihn zu verdoppeln.
    $this->post("/work-times/{$employee->id}/overtime", ['month' => '2026-11']);

    expect(OvertimeEntry::withoutGlobalScopes()->count())->toBe(1);
});

test('übersicht, monatsblatt und druckansicht liefern die zahlen', function () {
    $this->travelTo('2026-12-01 09:00');
    [, $employee] = workTimeSetup();
    $this->put("/work-times/{$employee->id}/days/2026-11-02", ['starts_at' => '07:00', 'ends_at' => '17:30', 'break_hours' => 0.5, 'note' => 'Wiener Neustadt']);

    $this->get('/work-times?month=2026-11')->assertInertia(fn ($page) => $page
        ->component('work-times/index')
        ->where('month.label', 'November 2026')
        ->where('rows.0.name', 'Bauer Ferenc')
        ->where('rows.0.total', 10)
        ->where('rows.0.target', 170)
        ->where('rows.0.missing', 16));

    $this->get("/work-times/{$employee->id}?month=2026-11")->assertInertia(fn ($page) => $page
        ->component('work-times/show')
        ->where('canWrite', true)
        ->has('sheet.days', 30)
        ->where('sheet.days.1.starts_at', '07:00')
        ->where('sheet.days.1.actual', 10)
        ->where('sheet.days.1.recorded', true)
        ->where('sheet.days.0.holiday_name', 'Allerheiligen'));

    $this->get("/work-times/{$employee->id}/print?month=2026-11")
        ->assertOk()
        ->assertSee('Arbeitszeitaufzeichnung')
        ->assertSee('Bauer Ferenc')
        ->assertSee('November 2026')
        ->assertSee('Wiener Neustadt');
});

test('die baustelle sieht nur das eigene blatt und darf nichts ändern', function () {
    [$company, $own, $user] = workTimeSetup(CompanyRole::Site);
    app(CompanyContext::class)->set($company);
    $own->update(['user_id' => $user->id]);
    $other = Employee::factory()->create(['company_id' => $company->id]);
    app(CompanyContext::class)->clear();

    $this->get('/work-times?month=2026-11')->assertRedirect("/work-times/{$own->id}?month=2026-11");
    $this->get("/work-times/{$own->id}?month=2026-11")->assertInertia(fn ($page) => $page
        ->where('canWrite', false)
        ->where('overtime', null)
        ->where('employees', []));
    $this->get("/work-times/{$own->id}/print")->assertOk();

    $this->get("/work-times/{$other->id}")->assertForbidden();
    $this->get("/work-times/{$other->id}/print")->assertForbidden();
    $this->put("/work-times/{$own->id}/days/2026-11-02", ['sick_hours' => 10])->assertForbidden();
    $this->post("/work-times/{$own->id}/fill", ['month' => '2026-11'])->assertForbidden();
    $this->patch("/work-times/{$own->id}/schedule", ['target_hours' => [8, 8, 8, 8, 8, 0, 0], 'work_start' => '07:00'])->assertForbidden();
    $this->post("/work-times/{$own->id}/overtime", ['month' => '2026-11'])->assertForbidden();
});

test('ohne verknüpften mitarbeiter gibt es für die baustelle einen hinweis', function () {
    actingMember(CompanyRole::Site);

    $this->get('/work-times')->assertInertia(fn ($page) => $page
        ->component('work-times/index')
        ->where('unlinked', true)
        ->where('rows', []));
});

test('fremde mitarbeiter bleiben unerreichbar', function () {
    workTimeSetup();
    $foreign = Employee::factory()->create(['company_id' => Company::factory()->create()->id]);

    $this->get("/work-times/{$foreign->id}")->assertNotFound();
    $this->put("/work-times/{$foreign->id}/days/2026-11-02", ['sick_hours' => 10])->assertNotFound();
});
