import { Head, router, useForm } from '@inertiajs/react';
import { Printer, Wand2, X } from 'lucide-react';
import { useState } from 'react';
import type { FocusEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { MonthSwitch } from '@/components/work-times/month-switch';
import type { MonthNav } from '@/components/work-times/month-switch';
import { formatDate } from '@/lib/format';
import { formatHours, normalizeClock, parseHours } from '@/lib/hours';

type WeekSum = { total: number; target: number; diff: number };

type Day = {
    date: string;
    weekday: string;
    weekend: boolean;
    holiday_name: string | null;
    on_vacation: boolean;
    vacation_note: string | null;
    starts_at: string | null;
    ends_at: string | null;
    break_hours: number;
    actual: number;
    holiday: number;
    vacation: number;
    sick: number;
    other: number;
    note: string | null;
    total: number;
    target: number;
    recorded: boolean;
    missing: boolean;
    week: WeekSum | null;
};

type Totals = {
    actual: number;
    holiday: number;
    vacation: number;
    sick: number;
    other: number;
    total: number;
    target: number;
    diff: number;
};

type Props = {
    employee: { id: number; name: string; started_on: string | null };
    month: MonthNav;
    sheet: {
        month: string;
        days: Day[];
        totals: Totals;
        missing: number;
        weekly_target: number;
    };
    fillable: number;
    schedule: { target_hours: number[]; work_start: string };
    canWrite: boolean;
    overtime: { booked: number | null } | null;
    employees: { id: number; name: string }[];
};

const WEEKDAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

// Nach dem Speichern eines Tages nur das Blatt neu laden — nicht die
// ganze Seite.
const RELOAD = ['sheet', 'fillable', 'overtime'];

const minutes = (clock: string) =>
    Number(clock.slice(0, 2)) * 60 + Number(clock.slice(3, 5));

/**
 * Arbeitszeitaufzeichnung eines Mitarbeiters für einen Monat — das
 * bisherige Excel-Blatt: je Tag Beginn, Ende, Pause und Abwesenheiten,
 * je Woche Summe gegen Soll, unten der Monatssaldo. Eine Zeile wird
 * gespeichert, sobald man sie verlässt.
 */
export default function WorkTimesShow({
    employee,
    month,
    sheet,
    fillable,
    schedule,
    canWrite,
    overtime,
    employees,
}: Props) {
    const base = `/work-times/${employee.id}`;
    const { totals } = sheet;

    return (
        <>
            <Head title={`Arbeitszeit ${employee.name}`} />
            <div className="flex h-full flex-1 flex-col gap-5 p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading
                        title={employee.name}
                        description={[
                            `Arbeitszeitaufzeichnung ${month.label}`,
                            `${formatHours(sheet.weekly_target, { always: true })} Std / Woche`,
                            employee.started_on
                                ? `Eintritt ${formatDate(employee.started_on)}`
                                : null,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    />
                    <div className="flex flex-wrap items-center gap-2">
                        {employees.length > 1 && (
                            <Select
                                value={String(employee.id)}
                                onValueChange={(value) =>
                                    router.get(`/work-times/${value}`, {
                                        month: month.value,
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="w-48"
                                    aria-label="Mitarbeiter"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {employees.map((other) => (
                                        <SelectItem
                                            key={other.id}
                                            value={String(other.id)}
                                        >
                                            {other.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                        <MonthSwitch month={month} href={base} />
                        <Button variant="outline" asChild>
                            <a
                                href={`${base}/print?month=${month.value}`}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <Printer className="size-4" />
                                Drucken / PDF
                            </a>
                        </Button>
                    </div>
                </div>

                {canWrite && (
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                        <Button
                            variant="outline"
                            disabled={fillable === 0}
                            onClick={() =>
                                router.post(
                                    `${base}/fill`,
                                    { month: month.value },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            <Wand2 className="size-4" />
                            {fillable > 0
                                ? `${fillable} ${fillable === 1 ? 'Tag' : 'Tage'} aus Einteilung und Zeiten ausfüllen`
                                : 'Aus Einteilung und Zeiten ausfüllen'}
                        </Button>
                        {sheet.missing > 0 && (
                            <span className="text-amber-700 dark:text-amber-400">
                                {sheet.missing}{' '}
                                {sheet.missing === 1
                                    ? 'Arbeitstag ist'
                                    : 'Arbeitstage sind'}{' '}
                                noch ohne Eintrag.
                            </span>
                        )}
                        <span className="text-muted-foreground">
                            Eine Zeile wird gespeichert, sobald Sie sie
                            verlassen. Uhrzeit einfach tippen: 7 oder 1730.
                        </span>
                    </div>
                )}

                <div className="overflow-x-auto rounded-lg border border-sidebar-border/70 dark:border-sidebar-border">
                    <table className="w-full min-w-[980px] text-sm tabular-nums">
                        <thead>
                            <tr className="border-b border-sidebar-border/70 text-xs text-muted-foreground dark:border-sidebar-border">
                                <th className="p-2 text-left font-medium">
                                    Tag
                                </th>
                                <th className="p-2 text-left font-medium">
                                    Beginn
                                </th>
                                <th className="p-2 text-left font-medium">
                                    Ende
                                </th>
                                <th className="p-2 text-left font-medium">
                                    Pause
                                </th>
                                <th className="p-2 text-right font-medium">
                                    Istzeit
                                </th>
                                <th className="p-2 text-left font-medium">
                                    Feiert.
                                </th>
                                <th className="p-2 text-left font-medium">
                                    Urlaub
                                </th>
                                <th className="p-2 text-left font-medium">
                                    Krank
                                </th>
                                <th
                                    className="p-2 text-left font-medium"
                                    title="Sonstige Abwesenheit"
                                >
                                    S.Abw.
                                </th>
                                <th className="w-full p-2 text-left font-medium">
                                    Anmerkung
                                </th>
                                <th className="p-2 text-right font-medium">
                                    Summe
                                </th>
                                <th className="p-2 text-right font-medium">
                                    Soll
                                </th>
                                <th className="p-2 text-right font-medium">
                                    +/−
                                </th>
                                {canWrite && <th className="w-8" />}
                            </tr>
                        </thead>
                        <tbody>
                            {sheet.days.map((day) => (
                                <DayRow
                                    // Neue Serverwerte = frische Zeile.
                                    key={`${day.date}|${day.recorded}|${day.starts_at}|${day.ends_at}|${day.break_hours}|${day.holiday}|${day.vacation}|${day.sick}|${day.other}|${day.note}`}
                                    day={day}
                                    base={base}
                                    canWrite={canWrite}
                                />
                            ))}
                        </tbody>
                        <tfoot>
                            <tr className="border-t-2 border-foreground/40 bg-muted/50 font-semibold">
                                <td className="p-2" colSpan={4}>
                                    Monat gesamt
                                </td>
                                <td className="p-2 text-right">
                                    {formatHours(totals.actual, {
                                        always: true,
                                    })}
                                </td>
                                <td className="p-2">
                                    {formatHours(totals.holiday)}
                                </td>
                                <td className="p-2">
                                    {formatHours(totals.vacation)}
                                </td>
                                <td className="p-2">
                                    {formatHours(totals.sick)}
                                </td>
                                <td className="p-2">
                                    {formatHours(totals.other)}
                                </td>
                                <td />
                                <td className="p-2 text-right">
                                    {formatHours(totals.total, {
                                        always: true,
                                    })}
                                </td>
                                <td className="p-2 text-right">
                                    {formatHours(totals.target, {
                                        always: true,
                                    })}
                                </td>
                                <td
                                    className={`p-2 text-right ${totals.diff < 0 ? 'text-red-600' : ''}`}
                                >
                                    {formatHours(totals.diff, {
                                        always: true,
                                        signed: true,
                                    })}
                                </td>
                                {canWrite && <td />}
                            </tr>
                        </tfoot>
                    </table>
                </div>

                {overtime && (
                    <OvertimeLine
                        base={base}
                        month={month}
                        diff={totals.diff}
                        booked={overtime.booked}
                    />
                )}

                {canWrite && (
                    <ScheduleForm
                        key={`${schedule.target_hours.join('|')}|${schedule.work_start}`}
                        base={base}
                        schedule={schedule}
                    />
                )}
            </div>
        </>
    );
}

type RowState = {
    starts_at: string;
    ends_at: string;
    break_hours: string;
    holiday_hours: string;
    vacation_hours: string;
    sick_hours: string;
    other_hours: string;
    note: string;
};

const field = (value: number) => (value === 0 ? '' : formatHours(value));

function DayRow({
    day,
    base,
    canWrite,
}: {
    day: Day;
    base: string;
    canWrite: boolean;
}) {
    // Feiertag und Urlaub stehen schon als Wert in der Zeile — wer dort
    // etwas ergänzt, speichert sie mit und verliert sie nicht.
    const initial: RowState = {
        starts_at: day.starts_at ?? '',
        ends_at: day.ends_at ?? '',
        break_hours: field(day.break_hours),
        holiday_hours: field(day.holiday),
        vacation_hours: field(day.vacation),
        sick_hours: field(day.sick),
        other_hours: field(day.other),
        note: day.note ?? '',
    };
    const [row, setRow] = useState<RowState>(initial);
    // Zuletzt gespeicherter Stand — daran misst sich „geändert".
    const [saved, setSaved] = useState<RowState>(initial);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const dirty = (Object.keys(saved) as (keyof RowState)[]).some(
        (key) => row[key] !== saved[key],
    );

    const startsAt = normalizeClock(row.starts_at);
    const endsAt = normalizeClock(row.ends_at);
    const worked =
        startsAt && endsAt
            ? Math.max(
                  0,
                  (minutes(endsAt) - minutes(startsAt)) / 60 -
                      parseHours(row.break_hours),
              )
            : 0;
    const total =
        worked +
        parseHours(row.holiday_hours) +
        parseHours(row.vacation_hours) +
        parseHours(row.sick_hours) +
        parseHours(row.other_hours);

    const save = () => {
        if (!dirty || saving) {
            return;
        }

        if (startsAt === null || endsAt === null) {
            setError('Uhrzeit bitte wie 7:00 oder 17:30 eingeben.');

            return;
        }

        const sent = { ...row, starts_at: startsAt, ends_at: endsAt };

        setSaving(true);
        setError(null);
        router.put(
            `${base}/days/${day.date}`,
            {
                starts_at: startsAt || null,
                ends_at: endsAt || null,
                break_hours: parseHours(row.break_hours),
                holiday_hours: parseHours(row.holiday_hours),
                vacation_hours: parseHours(row.vacation_hours),
                sick_hours: parseHours(row.sick_hours),
                other_hours: parseHours(row.other_hours),
                note: row.note.trim() || null,
            },
            {
                // Zeilen speichern unabhängig voneinander — wer schnell
                // weitertippt, bricht den Vorgänger nicht ab.
                async: true,
                preserveScroll: true,
                preserveState: true,
                only: RELOAD,
                onSuccess: () => {
                    setSaved(sent);
                    setRow((current) => (current === row ? sent : current));
                },
                onError: (errors) =>
                    setError(Object.values(errors)[0] ?? 'Nicht gespeichert.'),
                onFinish: () => setSaving(false),
            },
        );
    };

    const leave = (event: FocusEvent<HTMLTableRowElement>) => {
        if (!event.currentTarget.contains(event.relatedTarget)) {
            save();
        }
    };

    const set = (key: keyof RowState) => (value: string) => {
        setError(null);
        setRow((current) => ({ ...current, [key]: value }));
    };

    const hint =
        day.holiday_name ??
        (day.on_vacation
            ? `Urlaub${day.vacation_note ? ` (${day.vacation_note})` : ''}`
            : null);

    const tone = day.missing
        ? 'bg-amber-50 dark:bg-amber-950/20'
        : day.weekend
          ? 'bg-muted/40 text-muted-foreground'
          : '';

    return (
        <>
            <tr
                className={`border-b border-sidebar-border/50 dark:border-sidebar-border ${tone}`}
                onBlur={canWrite ? leave : undefined}
                onKeyDown={(event) => {
                    if (canWrite && event.key === 'Enter') {
                        event.preventDefault();
                        save();
                    }
                }}
            >
                <td className="p-1.5 pl-2 whitespace-nowrap">
                    <span className="inline-block w-7 font-medium">
                        {day.weekday}
                    </span>
                    {Number(day.date.slice(8, 10))}.
                    {day.missing && (
                        <span className="ml-2 text-xs text-amber-700 dark:text-amber-400">
                            fehlt
                        </span>
                    )}
                </td>
                {canWrite ? (
                    <>
                        <td className="p-1">
                            <CellInput
                                type="clock"
                                label={`Beginn ${day.date}`}
                                value={row.starts_at}
                                onChange={set('starts_at')}
                            />
                        </td>
                        <td className="p-1">
                            <CellInput
                                type="clock"
                                label={`Ende ${day.date}`}
                                value={row.ends_at}
                                onChange={set('ends_at')}
                            />
                        </td>
                        <td className="p-1">
                            <CellInput
                                label={`Pause ${day.date}`}
                                value={row.break_hours}
                                onChange={set('break_hours')}
                            />
                        </td>
                        <td className="p-2 text-right">
                            {formatHours(worked)}
                        </td>
                        <td className="p-1">
                            <CellInput
                                label={`Feiertag ${day.date}`}
                                value={row.holiday_hours}
                                onChange={set('holiday_hours')}
                            />
                        </td>
                        <td className="p-1">
                            <CellInput
                                label={`Urlaub ${day.date}`}
                                value={row.vacation_hours}
                                onChange={set('vacation_hours')}
                            />
                        </td>
                        <td className="p-1">
                            <CellInput
                                label={`Krank ${day.date}`}
                                value={row.sick_hours}
                                onChange={set('sick_hours')}
                            />
                        </td>
                        <td className="p-1">
                            <CellInput
                                label={`Sonstige Abwesenheit ${day.date}`}
                                value={row.other_hours}
                                onChange={set('other_hours')}
                            />
                        </td>
                        <td className="p-1">
                            <CellInput
                                type="text"
                                label={`Anmerkung ${day.date}`}
                                value={row.note}
                                onChange={set('note')}
                                placeholder={hint ?? ''}
                                className="w-full min-w-40 text-left"
                            />
                        </td>
                    </>
                ) : (
                    <>
                        <td className="p-2">{day.starts_at}</td>
                        <td className="p-2">{day.ends_at}</td>
                        <td className="p-2">{formatHours(day.break_hours)}</td>
                        <td className="p-2 text-right">
                            {formatHours(day.actual)}
                        </td>
                        <td className="p-2">{formatHours(day.holiday)}</td>
                        <td className="p-2">{formatHours(day.vacation)}</td>
                        <td className="p-2">{formatHours(day.sick)}</td>
                        <td className="p-2">{formatHours(day.other)}</td>
                        <td className="p-2 text-left">{day.note ?? hint}</td>
                    </>
                )}
                <td className="p-2 text-right">{formatHours(total)}</td>
                <td className="p-2 text-right text-muted-foreground">
                    {formatHours(day.target)}
                </td>
                <td className="p-2 text-right text-xs text-muted-foreground">
                    {saving ? '…' : dirty ? '●' : ''}
                </td>
                {canWrite && (
                    <td className="p-0.5">
                        {day.recorded && (
                            <button
                                type="button"
                                title="Zeile leeren"
                                aria-label={`Zeile ${day.date} leeren`}
                                className="rounded p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground"
                                onClick={() =>
                                    router.delete(`${base}/days/${day.date}`, {
                                        async: true,
                                        preserveScroll: true,
                                        preserveState: true,
                                        only: RELOAD,
                                    })
                                }
                            >
                                <X className="size-3.5" />
                            </button>
                        )}
                    </td>
                )}
            </tr>
            {error && (
                <tr className="bg-red-50 text-sm text-red-700 dark:bg-red-950/30 dark:text-red-300">
                    <td />
                    <td className="p-1.5" colSpan={canWrite ? 13 : 12}>
                        {error}
                    </td>
                </tr>
            )}
            {day.week && (
                <tr className="border-b-2 border-sidebar-border bg-muted/60 text-sm font-medium">
                    <td
                        className="p-1.5 pl-2 text-xs text-muted-foreground"
                        colSpan={10}
                    >
                        Woche
                    </td>
                    <td className="p-1.5 pr-2 text-right">
                        {formatHours(day.week.total, { always: true })}
                    </td>
                    <td className="p-1.5 pr-2 text-right">
                        {formatHours(day.week.target, { always: true })}
                    </td>
                    <td
                        className={`p-1.5 pr-2 text-right ${day.week.diff < 0 ? 'text-red-600' : ''}`}
                    >
                        {formatHours(day.week.diff, {
                            always: true,
                            signed: true,
                        })}
                    </td>
                    {canWrite && <td />}
                </tr>
            )}
        </>
    );
}

function CellInput({
    value,
    onChange,
    label,
    type = 'hours',
    placeholder,
    className = 'w-14',
}: {
    value: string;
    onChange: (value: string) => void;
    label: string;
    type?: 'hours' | 'clock' | 'text';
    placeholder?: string;
    className?: string;
}) {
    return (
        <input
            type="text"
            inputMode={
                type === 'hours'
                    ? 'decimal'
                    : type === 'clock'
                      ? 'numeric'
                      : undefined
            }
            aria-label={label}
            value={value}
            placeholder={placeholder}
            maxLength={type === 'text' ? 255 : 8}
            onChange={(event) => onChange(event.target.value)}
            onBlur={() => {
                // „7" oder „1730" wird beim Verlassen zu 07:00 bzw. 17:30.
                const clock = type === 'clock' ? normalizeClock(value) : null;

                if (clock !== null && clock !== value) {
                    onChange(clock);
                }
            }}
            className={`h-8 rounded-md border border-input/50 bg-transparent px-1.5 text-sm tabular-nums outline-none hover:border-input focus:border-ring focus:bg-background ${className}`}
        />
    );
}

function OvertimeLine({
    base,
    month,
    diff,
    booked,
}: {
    base: string;
    month: MonthNav;
    diff: number;
    booked: number | null;
}) {
    const upToDate = booked !== null && Math.abs(booked - diff) < 0.005;
    const book = () => {
        if (
            booked === null ||
            window.confirm(
                `Für ${month.label} stehen schon ${formatHours(booked, { always: true, signed: true })} h im Überstundenkonto. Durch ${formatHours(diff, { always: true, signed: true })} h ersetzen?`,
            )
        ) {
            router.post(
                `${base}/overtime`,
                { month: month.value },
                { preserveScroll: true },
            );
        }
    };

    return (
        <div className="flex flex-wrap items-center gap-3 text-sm">
            {booked !== null && (
                <span className="text-muted-foreground">
                    Im Überstundenkonto für {month.label}:{' '}
                    <span className="font-medium text-foreground">
                        {formatHours(booked, { always: true, signed: true })} h
                    </span>
                </span>
            )}
            {!upToDate && (
                <Button variant="outline" size="sm" onClick={book}>
                    Saldo {formatHours(diff, { always: true, signed: true })} h
                    ins Überstundenkonto übernehmen
                </Button>
            )}
        </div>
    );
}

function ScheduleForm({
    base,
    schedule,
}: {
    base: string;
    schedule: { target_hours: number[]; work_start: string };
}) {
    const { data, setData, patch, processing, errors, transform } = useForm({
        target_hours: schedule.target_hours.map((hours) =>
            formatHours(hours, { always: true }),
        ),
        work_start: schedule.work_start,
    });

    transform((current) => ({
        ...current,
        target_hours: current.target_hours.map(parseHours),
    }));

    return (
        <details className="max-w-3xl rounded-lg border border-dashed border-sidebar-border/70 p-3 text-sm dark:border-sidebar-border">
            <summary className="cursor-pointer font-medium">
                Sollzeiten:{' '}
                {schedule.target_hours
                    .map((hours, index) =>
                        hours > 0
                            ? `${WEEKDAYS[index]} ${formatHours(hours)}`
                            : null,
                    )
                    .filter(Boolean)
                    .join(' · ') || 'keine'}{' '}
                · Beginn {schedule.work_start}
            </summary>
            <form
                className="mt-3 flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    patch(`${base}/schedule`, { preserveScroll: true });
                }}
            >
                {WEEKDAYS.map((weekday, index) => (
                    <div key={weekday} className="grid w-14 gap-1">
                        <Label htmlFor={`target-${index}`}>{weekday}</Label>
                        <Input
                            id={`target-${index}`}
                            inputMode="decimal"
                            value={data.target_hours[index]}
                            onChange={(event) =>
                                setData(
                                    'target_hours',
                                    data.target_hours.map((value, position) =>
                                        position === index
                                            ? event.target.value
                                            : value,
                                    ),
                                )
                            }
                        />
                    </div>
                ))}
                <div className="grid w-28 gap-1">
                    <Label htmlFor="work-start">Beginn</Label>
                    <Input
                        id="work-start"
                        type="time"
                        value={data.work_start}
                        onChange={(event) =>
                            setData('work_start', event.target.value)
                        }
                        required
                    />
                </div>
                <Button type="submit" disabled={processing}>
                    Speichern
                </Button>
            </form>
            <InputError message={Object.values(errors)[0]} className="mt-2" />
            <p className="mt-2 text-muted-foreground">
                Sollstunden je Wochentag. Feiertage und eingetragener Urlaub
                zählen mit diesen Stunden; der Beginn dient als Vorschlag beim
                Ausfüllen.
            </p>
        </details>
    );
}

WorkTimesShow.layout = ({ employee }: Props) => ({
    breadcrumbs: [
        { title: 'Arbeitszeit', href: '/work-times' },
        { title: employee.name, href: `/work-times/${employee.id}` },
    ],
});
