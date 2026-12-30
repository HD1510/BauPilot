import { Head, Link, router, usePage, usePoll } from '@inertiajs/react';
import {
    Check,
    ChevronDown,
    ChevronRight,
    ExternalLink,
    Inbox,
    Paperclip,
    RefreshCw,
    Settings,
    TriangleAlert,
    Undo2,
    UserPlus,
} from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import Heading from '@/components/heading';
import { AssignPartnerDialog } from '@/components/inbox/assign-partner-dialog';
import type { PartnerOption } from '@/components/inbox/assign-partner-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type Category = { value: string; label: string };

type Message = {
    id: number;
    from_name: string | null;
    from_email: string | null;
    subject: string | null;
    summary: string | null;
    preview: string | null;
    category: string;
    needs_action: boolean;
    has_attachments: boolean;
    web_link: string | null;
    received_at: string;
    done: boolean;
    sorting: boolean;
    customer: { id: number; name: string } | null;
    supplier: { id: number; name: string } | null;
    partner_source: 'address' | 'domain' | 'name' | 'manual' | null;
    project: { id: number; title: string } | null;
    project_source: 'thread' | 'text' | 'customer' | 'ai' | 'manual' | null;
};

// Woran das Projekt erkannt wurde.
const projectSourceLabels: Record<string, string> = {
    thread: 'Aus demselben Gesprächsverlauf',
    text: 'Baustellenadresse oder Projekttitel steht in der E-Mail',
    customer: 'Vermutet: laufendes Projekt dieses Kunden',
    ai: 'Von der KI erkannt',
    manual: 'Von Hand zugeordnet',
};

// Woran die Zuordnung erkannt wurde – als Hinweis an der Kennzeichnung.
const partnerSourceLabels: Record<string, string> = {
    address: 'Erkannt an der E-Mail-Adresse',
    domain: 'Erkannt an der Firmen-Domain',
    name: 'Erkannt am Absendernamen',
    manual: 'Von Hand zugeordnet',
};

type Props = {
    today: string;
    mailbox: {
        address: string;
        last_synced_at: string | null;
        last_error: string | null;
    } | null;
    canManageMailbox: boolean;
    categories: Category[];
    messages: Message[];
    doneCount: number;
    showDone: boolean;
    // Erst geladen, wenn der Zuordnen-Dialog geöffnet wird.
    partners?: PartnerOption[];
};

// Werbung liest niemand zuerst – die Gruppe startet zugeklappt.
const COLLAPSED_BY_DEFAULT = ['advertising'];

function longDate(value: string): string {
    return new Date(`${value}T00:00:00`).toLocaleDateString('de-AT', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });
}

function dayKey(date: Date): string {
    return `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`;
}

/** „07:12", „gestern 16:40" oder „Mo., 28.12. 16:40". */
function receivedLabel(value: string, now: Date): string {
    const date = new Date(value);
    const time = date.toLocaleTimeString('de-AT', {
        hour: '2-digit',
        minute: '2-digit',
    });
    const yesterday = new Date(now);

    yesterday.setDate(now.getDate() - 1);

    if (dayKey(date) === dayKey(now)) {
        return time;
    }

    if (dayKey(date) === dayKey(yesterday)) {
        return `gestern ${time}`;
    }

    return `${date.toLocaleDateString('de-AT', {
        weekday: 'short',
        day: '2-digit',
        month: '2-digit',
    })} ${time}`;
}

function syncedLabel(value: string | null, now: Date): string {
    if (!value) {
        return 'noch nie abgerufen';
    }

    const label = receivedLabel(value, now);

    return `zuletzt abgerufen ${/^\d/.test(label) ? `heute ${label}` : label}`;
}

function greeting(hour: number): string {
    if (hour < 11) {
        return 'Guten Morgen';
    }

    return hour < 18 ? 'Hallo' : 'Guten Abend';
}

/**
 * Startseite für Büro und Admin: der Überblick am Morgen. Erste
 * Funktion: die neuen E-Mails des Firmenpostfachs, nach Kategorien
 * sortiert und in einem Satz zusammengefasst.
 */
export default function Start({
    today,
    mailbox,
    canManageMailbox,
    categories,
    messages,
    doneCount,
    showDone,
    partners,
}: Props) {
    const { auth } = usePage().props;
    const [now] = useState(() => new Date());
    const [filter, setFilter] = useState<string>('all');
    const [fetching, setFetching] = useState(false);
    const [collapsed, setCollapsed] = useState<string[]>(COLLAPSED_BY_DEFAULT);
    const [assigning, setAssigning] = useState<number | null>(null);

    const open = useMemo(
        () => messages.filter((message) => !message.done),
        [messages],
    );
    const actionCount = open.filter((message) => message.needs_action).length;
    const sorting = messages.some((message) => message.sorting);

    // Solange die KI im Hintergrund sortiert, lädt die Liste leise nach.
    const { start, stop } = usePoll(
        4000,
        { only: ['messages', 'mailbox', 'doneCount'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (sorting) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [sorting, start, stop]);

    const visible = messages.filter((message) => {
        if (filter === 'all') {
            return true;
        }

        if (filter === 'action') {
            return message.needs_action && !message.done;
        }

        return message.category === filter;
    });

    const groups = categories
        .map((category) => ({
            ...category,
            messages: visible.filter(
                (message) => message.category === category.value,
            ),
            openCount: open.filter(
                (message) => message.category === category.value,
            ).length,
        }))
        .filter((group) => group.messages.length > 0);

    const fetchNow = () =>
        router.post(
            '/inbox/sync',
            {},
            {
                preserveScroll: true,
                onStart: () => setFetching(true),
                onFinish: () => setFetching(false),
            },
        );

    return (
        <>
            <Head title="Startseite" />
            <div className="flex h-full w-full max-w-4xl flex-1 flex-col gap-6 p-4">
                <Heading
                    title={`${greeting(now.getHours())}, ${auth.user.name.split(' ')[0]}`}
                    description={longDate(today)}
                />

                <section className="-mt-2 flex min-w-0 flex-col gap-4">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <Heading
                            variant="small"
                            title="E-Mails"
                            description={
                                mailbox
                                    ? `${mailbox.address} · ${syncedLabel(mailbox.last_synced_at, now)}`
                                    : 'Die neuen E-Mails Ihres Firmenpostfachs, jeden Morgen sortiert'
                            }
                        />
                        {mailbox && (
                            <div className="flex items-center gap-2">
                                <Button
                                    variant="outline"
                                    onClick={fetchNow}
                                    disabled={fetching}
                                >
                                    <RefreshCw
                                        className={`size-4 ${fetching ? 'animate-spin' : ''}`}
                                    />
                                    Jetzt abrufen
                                </Button>
                                {canManageMailbox && (
                                    <Button variant="ghost" size="icon" asChild>
                                        <Link
                                            href="/mailbox"
                                            aria-label="Postfach verwalten"
                                            title="Postfach verwalten"
                                        >
                                            <Settings className="size-4" />
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>

                    {mailbox === null && (
                        <NoMailbox canManage={canManageMailbox} />
                    )}

                    {mailbox?.last_error && (
                        <div className="flex items-start gap-2 rounded-lg border border-amber-500/50 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
                            <TriangleAlert className="mt-0.5 size-4 shrink-0 text-amber-600" />
                            <p>
                                Der letzte Abruf hat nicht geklappt:{' '}
                                {mailbox.last_error}{' '}
                                {canManageMailbox ? (
                                    <Link
                                        href="/mailbox"
                                        className="underline underline-offset-2"
                                    >
                                        Postfach prüfen
                                    </Link>
                                ) : (
                                    'Bitte dem Administrator Bescheid geben.'
                                )}
                            </p>
                        </div>
                    )}

                    {mailbox && (
                        <>
                            <div className="flex flex-wrap gap-2">
                                <FilterChip
                                    label="Alle offenen"
                                    count={open.length}
                                    active={filter === 'all'}
                                    onClick={() => setFilter('all')}
                                />
                                <FilterChip
                                    label="Zu tun"
                                    count={actionCount}
                                    active={filter === 'action'}
                                    highlight
                                    onClick={() => setFilter('action')}
                                />
                                {categories.map((category) => {
                                    const count = open.filter(
                                        (message) =>
                                            message.category === category.value,
                                    ).length;

                                    return count === 0 &&
                                        filter !== category.value ? null : (
                                        <FilterChip
                                            key={category.value}
                                            label={category.label}
                                            count={count}
                                            active={filter === category.value}
                                            onClick={() =>
                                                setFilter(category.value)
                                            }
                                        />
                                    );
                                })}
                            </div>

                            {sorting && (
                                <p className="flex items-center gap-2 text-sm text-muted-foreground">
                                    <RefreshCw className="size-3.5 animate-spin" />
                                    Neue E-Mails werden gerade sortiert und
                                    zusammengefasst …
                                </p>
                            )}

                            {groups.map((group) => {
                                const isCollapsed =
                                    filter === 'all' &&
                                    collapsed.includes(group.value);

                                return (
                                    <div
                                        key={group.value}
                                        className="flex min-w-0 flex-col gap-2"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <button
                                                type="button"
                                                className="flex items-center gap-1.5 text-left text-sm font-medium"
                                                aria-expanded={!isCollapsed}
                                                onClick={() =>
                                                    setCollapsed((current) =>
                                                        current.includes(
                                                            group.value,
                                                        )
                                                            ? current.filter(
                                                                  (value) =>
                                                                      value !==
                                                                      group.value,
                                                              )
                                                            : [
                                                                  ...current,
                                                                  group.value,
                                                              ],
                                                    )
                                                }
                                            >
                                                {isCollapsed ? (
                                                    <ChevronRight className="size-4 text-muted-foreground" />
                                                ) : (
                                                    <ChevronDown className="size-4 text-muted-foreground" />
                                                )}
                                                {group.label}
                                                <span className="font-normal text-muted-foreground">
                                                    {group.openCount}
                                                </span>
                                            </button>
                                            {group.openCount > 1 && (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    className="h-7 text-xs text-muted-foreground"
                                                    onClick={() =>
                                                        router.post(
                                                            '/inbox/done',
                                                            {
                                                                category:
                                                                    group.value,
                                                            },
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    <Check className="size-3.5" />
                                                    Alle erledigt
                                                </Button>
                                            )}
                                        </div>
                                        {!isCollapsed && (
                                            <ul className="divide-y divide-sidebar-border/70 rounded-xl border border-sidebar-border/70 dark:divide-sidebar-border dark:border-sidebar-border">
                                                {group.messages.map(
                                                    (message) => (
                                                        <MessageRow
                                                            key={message.id}
                                                            message={message}
                                                            categories={
                                                                categories
                                                            }
                                                            now={now}
                                                            onAssign={() =>
                                                                setAssigning(
                                                                    message.id,
                                                                )
                                                            }
                                                        />
                                                    ),
                                                )}
                                            </ul>
                                        )}
                                    </div>
                                );
                            })}

                            {groups.length === 0 && (
                                <p className="rounded-xl border border-dashed border-sidebar-border/70 p-6 text-center text-sm text-muted-foreground dark:border-sidebar-border">
                                    {filter === 'all'
                                        ? mailbox.last_synced_at
                                            ? 'Keine offenen E-Mails – alles erledigt.'
                                            : 'Noch nichts abgerufen. Mit „Jetzt abrufen“ holen Sie die E-Mails der letzten Tage.'
                                        : 'In dieser Auswahl ist nichts offen.'}
                                </p>
                            )}

                            <div className="flex flex-wrap items-center justify-between gap-2 text-sm text-muted-foreground">
                                <span>
                                    Abruf jeden Morgen um 5:30 Uhr. Die E-Mails
                                    selbst bleiben in Outlook.
                                </span>
                                <Link
                                    href="/inbox/rules"
                                    className="underline underline-offset-2"
                                >
                                    Eigene Regeln
                                </Link>
                                {(doneCount > 0 || showDone) && (
                                    <Link
                                        href={
                                            showDone
                                                ? '/start'
                                                : '/start?erledigt=1'
                                        }
                                        preserveScroll
                                        className="underline underline-offset-2"
                                    >
                                        {showDone
                                            ? 'Erledigte ausblenden'
                                            : `Erledigte anzeigen (${doneCount})`}
                                    </Link>
                                )}
                            </div>
                        </>
                    )}
                </section>
            </div>

            <AssignPartnerDialog
                message={
                    messages.find((message) => message.id === assigning) ?? null
                }
                partners={partners}
                onClose={() => setAssigning(null)}
            />
        </>
    );
}

function NoMailbox({ canManage }: { canManage: boolean }) {
    return (
        <div className="flex flex-col items-start gap-3 rounded-xl border border-dashed border-sidebar-border/70 p-6 dark:border-sidebar-border">
            <Inbox className="size-6 text-muted-foreground" />
            <div>
                <p className="font-medium">Noch kein Postfach verbunden</p>
                <p className="text-sm text-muted-foreground">
                    Sobald das Firmenpostfach verbunden ist, stehen hier jeden
                    Morgen die neuen E-Mails – sortiert nach Anfragen,
                    Rechnungen, Terminen und mehr.
                </p>
            </div>
            {canManage ? (
                <Button asChild>
                    <Link href="/mailbox">Postfach verbinden</Link>
                </Button>
            ) : (
                <p className="text-sm text-muted-foreground">
                    Das Verbinden übernimmt der Administrator.
                </p>
            )}
        </div>
    );
}

function FilterChip({
    label,
    count,
    active,
    highlight = false,
    onClick,
}: {
    label: string;
    count: number;
    active: boolean;
    highlight?: boolean;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={`inline-flex h-9 items-center gap-1.5 rounded-full border px-3 text-sm transition-colors ${
                active
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'border-sidebar-border/70 hover:bg-accent dark:border-sidebar-border'
            }`}
        >
            {label}
            <span
                className={`tabular-nums ${
                    active
                        ? 'opacity-80'
                        : highlight && count > 0
                          ? 'font-semibold text-amber-600'
                          : 'text-muted-foreground'
                }`}
            >
                {count}
            </span>
        </button>
    );
}

function MessageRow({
    message,
    categories,
    now,
    onAssign,
}: {
    message: Message;
    categories: Category[];
    now: Date;
    onAssign: () => void;
}) {
    const sourceHint = partnerSourceLabels[message.partner_source ?? ''];

    const update = (data: { done?: boolean; category?: string }) =>
        router.patch(`/inbox/${message.id}`, data, {
            preserveScroll: true,
            preserveState: true,
            async: true,
            only: ['messages', 'doneCount'],
        });

    // Nach dem Verschieben von Hand: gleich anbieten, den Absender
    // künftig immer so einzuordnen.
    const changeCategory = (category: string) => {
        update({ category });

        const sender = message.from_email;

        if (!sender) {
            return;
        }

        const label =
            categories.find((entry) => entry.value === category)?.label ??
            category;

        toast(`Verschoben nach „${label}“`, {
            description: `Künftig alles von ${sender} so einordnen?`,
            duration: 12000,
            action: {
                label: 'Regel anlegen',
                onClick: () =>
                    router.post(
                        '/inbox/rules',
                        { kind: 'sender', pattern: sender, category },
                        { preserveScroll: true },
                    ),
            },
        });
    };

    return (
        <li
            className={`flex min-w-0 flex-col gap-1.5 border-l-4 p-3 first:rounded-tl-xl last:rounded-bl-xl ${
                message.done
                    ? 'border-l-transparent opacity-60'
                    : message.needs_action
                      ? 'border-l-amber-500'
                      : 'border-l-transparent'
            }`}
        >
            <div className="flex min-w-0 items-baseline justify-between gap-3">
                <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                    <span className="truncate font-medium">
                        {message.from_name ??
                            message.from_email ??
                            'Unbekannter Absender'}
                    </span>
                    {message.customer && (
                        <Badge variant="secondary" asChild>
                            <Link
                                href={`/customers/${message.customer.id}/edit`}
                                title={sourceHint}
                            >
                                Kunde: {message.customer.name}
                            </Link>
                        </Badge>
                    )}
                    {message.supplier && (
                        <Badge variant="secondary" asChild>
                            <Link
                                href={`/suppliers/${message.supplier.id}/edit`}
                                title={sourceHint}
                            >
                                Lieferant: {message.supplier.name}
                            </Link>
                        </Badge>
                    )}
                    {message.project && (
                        <Badge variant="outline" asChild>
                            <Link
                                href={`/projects/${message.project.id}`}
                                title={
                                    projectSourceLabels[
                                        message.project_source ?? ''
                                    ]
                                }
                            >
                                Projekt: {message.project.title}
                            </Link>
                        </Badge>
                    )}
                    {message.needs_action && !message.done && (
                        <Badge className="border-transparent bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-100">
                            Zu tun
                        </Badge>
                    )}
                </div>
                <time
                    dateTime={message.received_at}
                    className="shrink-0 text-xs whitespace-nowrap text-muted-foreground"
                >
                    {receivedLabel(message.received_at, now)}
                </time>
            </div>

            <p
                className={`flex min-w-0 items-center gap-1.5 text-sm ${message.done ? 'line-through' : ''}`}
            >
                {message.has_attachments && (
                    <Paperclip
                        className="size-3.5 shrink-0 text-muted-foreground"
                        aria-label="Mit Anhang"
                    />
                )}
                <span className="min-w-0 break-words">
                    {message.subject || '(kein Betreff)'}
                </span>
            </p>

            {(message.summary ?? message.preview) && (
                <p className="line-clamp-3 text-sm break-words text-muted-foreground">
                    {message.summary ?? message.preview}
                </p>
            )}

            <div className="mt-0.5 flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2">
                    {message.web_link && (
                        <a
                            href={message.web_link}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex h-8 items-center gap-1 rounded-md px-2 text-xs text-muted-foreground hover:bg-accent hover:text-foreground"
                        >
                            <ExternalLink className="size-3.5" />
                            In Outlook öffnen
                        </a>
                    )}
                    <select
                        aria-label="Kategorie ändern"
                        value={message.category}
                        onChange={(event) => changeCategory(event.target.value)}
                        className="h-8 max-w-[11rem] rounded-md border border-input/50 bg-transparent px-1.5 text-xs text-muted-foreground outline-none hover:border-input focus:border-ring"
                    >
                        {categories.map((category) => (
                            <option key={category.value} value={category.value}>
                                {category.label}
                            </option>
                        ))}
                    </select>
                    <button
                        type="button"
                        onClick={onAssign}
                        className="inline-flex h-8 items-center gap-1 rounded-md px-2 text-xs text-muted-foreground hover:bg-accent hover:text-foreground"
                    >
                        <UserPlus className="size-3.5" />
                        {message.customer || message.supplier || message.project
                            ? 'Zuordnung ändern'
                            : 'Zuordnen'}
                    </button>
                    {message.sorting && (
                        <span className="text-xs text-muted-foreground">
                            wird noch sortiert …
                        </span>
                    )}
                </div>
                <Button
                    variant={message.done ? 'ghost' : 'outline'}
                    size="sm"
                    className="h-8"
                    onClick={() => update({ done: !message.done })}
                >
                    {message.done ? (
                        <>
                            <Undo2 className="size-3.5" />
                            Wieder öffnen
                        </>
                    ) : (
                        <>
                            <Check className="size-3.5" />
                            Erledigt
                        </>
                    )}
                </Button>
            </div>
        </li>
    );
}

Start.layout = () => ({
    breadcrumbs: [{ title: 'Startseite', href: '/start' }],
});
