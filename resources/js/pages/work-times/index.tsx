import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { MonthSwitch } from '@/components/work-times/month-switch';
import type { MonthNav } from '@/components/work-times/month-switch';
import { formatHours } from '@/lib/hours';

type Row = {
    id: number;
    name: string;
    total: number;
    target: number;
    diff: number;
    missing: number;
};

type Props = { month: MonthNav; rows: Row[]; unlinked: boolean };

/**
 * Arbeitszeit — Monatsübersicht: je Mitarbeiter Summe, Soll und Saldo,
 * dazu wie viele Arbeitstage noch ohne Eintrag sind.
 */
export default function WorkTimesIndex({ month, rows, unlinked }: Props) {
    return (
        <>
            <Head title="Arbeitszeit" />
            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Heading
                        title="Arbeitszeit"
                        description={`Arbeitszeitaufzeichnung ${month.label} — je Mitarbeiter ein Monatsblatt`}
                    />
                    <MonthSwitch month={month} href="/work-times" />
                </div>

                {unlinked ? (
                    <p className="max-w-xl rounded-lg border border-amber-500/50 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
                        Ihr Benutzerkonto ist noch keinem Mitarbeiter zugeordnet
                        — deshalb gibt es hier kein Monatsblatt. Bitte im Büro
                        Bescheid geben.
                    </p>
                ) : (
                    <div className="max-w-3xl overflow-x-auto rounded-lg border border-sidebar-border/70 dark:border-sidebar-border">
                        <table className="w-full text-sm tabular-nums">
                            <thead>
                                <tr className="border-b border-sidebar-border/70 text-xs text-muted-foreground dark:border-sidebar-border">
                                    <th className="p-2.5 text-left font-medium">
                                        Mitarbeiter
                                    </th>
                                    <th className="p-2.5 text-right font-medium">
                                        Summe
                                    </th>
                                    <th className="p-2.5 text-right font-medium">
                                        Soll
                                    </th>
                                    <th className="p-2.5 text-right font-medium">
                                        +/−
                                    </th>
                                    <th className="p-2.5 text-right font-medium">
                                        Offen
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((row) => (
                                    <tr
                                        key={row.id}
                                        className="border-b border-sidebar-border/70 last:border-b-0 hover:bg-accent/50 dark:border-sidebar-border"
                                    >
                                        <td className="p-0">
                                            <Link
                                                href={`/work-times/${row.id}?month=${month.value}`}
                                                className="block p-2.5 font-medium underline-offset-2 hover:underline"
                                            >
                                                {row.name}
                                            </Link>
                                        </td>
                                        <td className="p-2.5 text-right">
                                            {formatHours(row.total, {
                                                always: true,
                                            })}
                                        </td>
                                        <td className="p-2.5 text-right text-muted-foreground">
                                            {formatHours(row.target, {
                                                always: true,
                                            })}
                                        </td>
                                        <td
                                            className={`p-2.5 text-right font-medium ${row.diff < 0 ? 'text-red-600' : ''}`}
                                        >
                                            {formatHours(row.diff, {
                                                always: true,
                                                signed: true,
                                            })}
                                        </td>
                                        <td className="p-2.5 text-right">
                                            {row.missing > 0 ? (
                                                <Badge variant="outline">
                                                    {row.missing}{' '}
                                                    {row.missing === 1
                                                        ? 'Tag'
                                                        : 'Tage'}
                                                </Badge>
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    —
                                                </span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                                {rows.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={5}
                                            className="p-4 text-center text-muted-foreground"
                                        >
                                            Noch keine aktiven Mitarbeiter
                                            angelegt.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}

WorkTimesIndex.layout = {
    breadcrumbs: [{ title: 'Arbeitszeit', href: '/work-times' }],
};
